<?php
declare(strict_types=1);
namespace App\Services\Fiscal\Cfdi40;

use RuntimeException;

/** Shared UTF-8/XML 1.0 and CFDI text-attribute constraints sourced from local SAT XSD. */
final class CfdiXmlTextValidator
{
    /** @var array<string, int> */
    private const MAX_LENGTH = [
        'Nombre' => 300,
        'NoIdentificacion' => 100,
        'Unidad' => 20,
        'Descripcion' => 1000,
        'Serie' => 25,
        'Folio' => 40,
    ];

    public function normalizeAttribute(string $attribute, string $value, bool $enforceSatPattern = true): string
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            throw new RuntimeException("El atributo fiscal {$attribute} no contiene UTF-8 válido. Corrija ese campo antes de generar el XML.");
        }
        if (preg_match('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', $value)) {
            throw new RuntimeException("El atributo fiscal {$attribute} contiene un carácter no permitido por XML 1.0. Corrija ese campo antes de generar el XML.");
        }
        $value = str_replace(["\t", "\n", "\r"], ' ', $value);
        if ($enforceSatPattern && isset(self::MAX_LENGTH[$attribute]) && mb_strlen($value, 'UTF-8') > self::MAX_LENGTH[$attribute]) {
            throw new RuntimeException("El atributo fiscal {$attribute} supera el máximo de ".self::MAX_LENGTH[$attribute].' caracteres permitido por CFDI 4.0. Reduzca el texto del campo.');
        }
        if ($enforceSatPattern && isset(self::MAX_LENGTH[$attribute]) && str_contains($value, '|')) {
            throw new RuntimeException("El atributo fiscal {$attribute} contiene el carácter |, excluido por el esquema CFDI 4.0. Corrija ese campo.");
        }
        return $value;
    }

    /** @return array{valid:bool, value:string, code:?string, message:?string} */
    public function inspect(string $attribute, string $value): array
    {
        try {
            return ['valid'=>true,'value'=>$this->normalizeAttribute($attribute,$value),'code'=>null,'message'=>null];
        } catch (RuntimeException $e) {
            $code = str_contains($e->getMessage(), 'UTF-8') ? 'XML_TEXT_ENCODING_INVALID'
                : (str_contains($e->getMessage(), 'máximo') ? 'CFDI_TEXT_TOO_LONG'
                    : (str_contains($e->getMessage(), 'carácter |') ? 'CFDI_TEXT_PATTERN_INVALID' : 'XML_TEXT_CHARACTER_INVALID'));
            return ['valid'=>false,'value'=>$value,'code'=>$code,'message'=>$e->getMessage()];
        }
    }
}
