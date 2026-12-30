<?php
declare(strict_types=1);

namespace App\Services\Fiscal;

use RuntimeException;

/** Read-only compatibility check: never changes tables or historical data. */
final class FiscalDraftDocumentSchemaInspector
{
    public function __construct(private mixed $db = null)
    {
        $this->db ??= db_connect();
    }

    public function mode(): string
    {
        if (!$this->db->tableExists('fiscal_documents') || !$this->db->fieldExists('source_draft_id','fiscal_documents'))
            throw new RuntimeException('FISCAL_DRAFT_SCHEMA_INCOMPATIBLE: falta source_draft_id.');
        if (!in_array($this->db->DBDriver,['MySQLi','SQLite3'],true))
            throw new RuntimeException('FISCAL_DRAFT_SCHEMA_INCOMPATIBLE: motor no reconocido.');
        $indexes=$this->db->getIndexData('fiscal_documents');
        $old=false;$active=false;$lookup=false;
        foreach($indexes as $index){
            $fields=array_values($index->fields);
            if($fields===['source_draft_id']){
                if($index->type==='UNIQUE')$old=true;
                elseif($index->type==='INDEX')$lookup=true;
            }
            if($fields===['active_source_draft_id']&&$index->type==='UNIQUE')$active=true;
        }
        $column=$this->db->fieldExists('active_source_draft_id','fiscal_documents');
        if($column&&$active&&$lookup&&!$old){
            foreach($this->db->getFieldData('fiscal_documents') as $field)
                if($field->name==='active_source_draft_id'&&$field->nullable===true)return 'modern';
        }
        if(!$column&&$old&&!$active)return 'legacy';
        throw new RuntimeException('FISCAL_DRAFT_SCHEMA_INCOMPATIBLE: indices de documentos por borrador incompletos.');
    }

    public function assertCanCreate(int $draftId,string $mode): void
    {
        if($mode==='legacy'&&$this->db->table('fiscal_documents')->where('source_draft_id',$draftId)->countAllResults())
            throw new RuntimeException('FISCAL_DRAFT_SCHEMA_INCOMPATIBLE: el indice legado no permite un reemplazo historico para este borrador.');
    }
}
