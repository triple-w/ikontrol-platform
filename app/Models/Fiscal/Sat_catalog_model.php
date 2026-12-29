<?php
namespace App\Models\Fiscal;

use App\Models\Crud_model;

abstract class Sat_catalog_model extends Crud_model
{
    /** Active SAT options with their person-type applicability for profile forms. */
    public function getActiveCompatibilityRows(): array
    {
        return $this->db->table($this->table)
            ->select('id, code, description, applies_to_individual, applies_to_company')
            ->where('is_active', 1)
            ->orderBy('code', 'ASC')
            ->get()->getResult();
    }

    public function getActiveDropdown(array $labelFields): array
    {
        $builder = $this->db->table($this->table)->select(array_merge(['id'], $labelFields))->where('is_active', 1);
        if ($labelFields) $builder->orderBy($labelFields[0], 'ASC');
        $result = [];
        foreach ($builder->get()->getResult() as $row) {
            $parts = [];
            foreach ($labelFields as $field) $parts[] = (string) ($row->$field ?? '');
            $result[(int) $row->id] = implode(' ', array_filter($parts, static fn ($value) => $value !== ''));
        }
        return $result;
    }
}
