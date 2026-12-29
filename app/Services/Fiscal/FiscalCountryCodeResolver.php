<?php
declare(strict_types=1);

namespace App\Services\Fiscal;

use RuntimeException;

/** Resolves fiscal residence codes against the country enumeration in SAT c_Pais. */
final class FiscalCountryCodeResolver
{
    /** @var array<string, true>|null */
    private static ?array $satCodes = null;

    public function normalize(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') return null;

        $upper = mb_strtoupper($value, 'UTF-8');
        if (in_array($upper, ['MǸX', 'MǸXICO'], true)) return 'MEX';
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $upper);
        $alias = strtoupper(trim(is_string($ascii) ? $ascii : $upper));
        $alias = preg_replace('/[^A-Z0-9]+/', '', $alias) ?? '';

        // The receiver profile column is CHAR(3): saving "México" historically
        // retained only "MÉX". Also accept its documented mojibake rendering.
        if (in_array($alias, ['MEX', 'MEXICO', 'MNX', 'MNXICO'], true)) return 'MEX';

        $code = strtoupper($value);
        if (!preg_match('/^[A-Z]{3}$/D', $code) || !isset($this->satCodes()[$code])) {
            throw new RuntimeException('La residencia fiscal debe ser una clave vigente del catálogo SAT c_Pais.');
        }
        return $code;
    }

    /** Returns only CFDI receptor attributes that apply to the receiver. */
    public function receiverAttributes(string $rfc, ?string $country, ?string $foreignTaxRegistration): array
    {
        $rfc = strtoupper(trim($rfc));
        $country = $this->normalize($country);
        $registration = trim((string) $foreignTaxRegistration);

        if ($rfc === 'XAXX010101000') {
            if ($country !== null && $country !== 'MEX') {
                throw new RuntimeException('El RFC genérico nacional no puede tener residencia fiscal extranjera.');
            }
            return ['fiscal_residence_country_code' => null, 'foreign_tax_registration' => null];
        }
        if ($rfc === 'XEXX010101000' && $country === 'MEX') {
            throw new RuntimeException('El RFC genérico extranjero no puede tener residencia fiscal MEX.');
        }
        if ($rfc === 'XEXX010101000' && $country === null) {
            throw new RuntimeException('El RFC genérico extranjero requiere una residencia fiscal extranjera válida.');
        }
        if ($registration !== '' && $country === null) {
            throw new RuntimeException('NumRegIdTrib requiere la residencia fiscal extranjera correspondiente.');
        }
        if ($country === null || $country === 'MEX') {
            return ['fiscal_residence_country_code' => null, 'foreign_tax_registration' => null];
        }

        if (mb_strlen($registration, 'UTF-8') > 40) {
            throw new RuntimeException('NumRegIdTrib no puede exceder 40 caracteres.');
        }
        return ['fiscal_residence_country_code' => $country, 'foreign_tax_registration' => $registration !== '' ? $registration : null];
    }

    /** @return array<string, true> */
    private function satCodes(): array
    {
        if (self::$satCodes !== null) return self::$satCodes;
        $path = ROOTPATH . 'resources/fiscal/sat/cfdi40/catCFDI.xsd';
        $xsd = is_file($path) ? file_get_contents($path) : false;
        if (!is_string($xsd) || !preg_match('/<xs:simpleType name="c_Pais">.*?<xs:restriction[^>]*>(.*?)<\/xs:restriction>.*?<\/xs:simpleType>/s', $xsd, $match)
            || !preg_match_all('/<xs:enumeration value="([A-Z]{3})"\s*\/>/', $match[1], $codes)) {
            throw new RuntimeException('No está disponible el catálogo local SAT c_Pais.');
        }
        self::$satCodes = array_fill_keys($codes[1], true);
        return self::$satCodes;
    }
}
