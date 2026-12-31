<?php

declare(strict_types=1);

namespace App\Services\Upgrade;

use App\Services\Upgrade\Legacy\PhysicalSchemaInspector;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use RuntimeException;

/** Directed, idempotent schema support for credit notes linked to external CFDIs. */
final class ExternalCreditNoteSourceSchemaUpgrade
{
    public function __construct(private BaseConnection $db)
    {
    }

    public function apply(): array
    {
        $state=$this->inspect();if($state['ready'])return$this->verify();
        $schema = new PhysicalSchemaInspector($this->db, (string) $this->db->DBPrefix);
        foreach (['fiscal_documents', 'fiscal_credit_notes', 'fiscal_credit_note_items', 'fiscal_document_relations'] as $table) {
            if (! $schema->tableExists($table)) throw new RuntimeException('EXTERNAL_CREDIT_NOTE_PREREQUISITE_MISSING:' . $table);
        }
        if (! in_array((string) $this->db->DBDriver, ['MySQLi', 'MySQL'], true)) {
            throw new RuntimeException('EXTERNAL_CREDIT_NOTE_UPGRADE_REQUIRES_MYSQL_COMPATIBLE_DDL');
        }

        $group = trim((string) $this->db->DBGroup);
        $forge = Database::forge($group !== '' ? $group : null);
        foreach ([
            ['fiscal_documents', 'invoice_id', ['type'=>'INT','unsigned'=>true,'null'=>true]],
            ['fiscal_credit_notes', 'source_fiscal_document_id', ['type'=>'BIGINT','unsigned'=>true,'null'=>true]],
            ['fiscal_credit_notes', 'source_invoice_id', ['type'=>'INT','unsigned'=>true,'null'=>true]],
            ['fiscal_document_relations', 'related_document_id', ['type'=>'BIGINT','unsigned'=>true,'null'=>true]],
        ] as [$table, $column, $definition]) {
            if ($schema->columnExists($table, $column)) $forge->modifyColumn($table, [$column => $definition]);
        }

        foreach ([
            'source_kind'=>['type'=>'VARCHAR','constraint'=>12,'default'=>'internal'],
            'source_external_uuid'=>['type'=>'CHAR','constraint'=>36,'null'=>true],
            'source_environment'=>['type'=>'VARCHAR','constraint'=>20,'null'=>true],
            'source_request_key'=>['type'=>'CHAR','constraint'=>36,'null'=>true],
            'source_declared_available'=>['type'=>'DECIMAL','constraint'=>'18,6','null'=>true],
            'source_snapshot_json'=>['type'=>'LONGTEXT','null'=>true],
        ] as $column => $definition) {
            if (! $schema->columnExists('fiscal_credit_notes', $column)) $forge->addColumn('fiscal_credit_notes', [$column => $definition]);
        }
        $this->ensureIndex('fiscal_credit_notes', 'uq_cn_source_request', ['source_request_key'], true);
        $this->ensureIndex('fiscal_credit_notes', 'idx_cn_external_source', ['source_external_uuid','source_environment'], false);
        if (! $schema->columnExists('fiscal_document_relations', 'related_uuid')) {
            $forge->addColumn('fiscal_document_relations', ['related_uuid'=>['type'=>'CHAR','constraint'=>36,'null'=>true]]);
        }
        if (! $schema->tableExists('fiscal_credit_note_external_items')) {
            $forge->addField([
                'id'=>['type'=>'BIGINT','unsigned'=>true,'auto_increment'=>true],
                'fiscal_credit_note_id'=>['type'=>'BIGINT','unsigned'=>true],
                'line_number'=>['type'=>'INT','unsigned'=>true],
                'product_id'=>['type'=>'INT','unsigned'=>true],
                'product_service_code'=>['type'=>'VARCHAR','constraint'=>8],
                'identification_number'=>['type'=>'VARCHAR','constraint'=>100,'null'=>true],
                'unit_code'=>['type'=>'VARCHAR','constraint'=>3],
                'unit_name'=>['type'=>'VARCHAR','constraint'=>50,'null'=>true],
                'description'=>['type'=>'VARCHAR','constraint'=>1000],
                'tax_object_code'=>['type'=>'VARCHAR','constraint'=>2],
                'quantity'=>['type'=>'DECIMAL','constraint'=>'18,6'],
                'original_quantity'=>['type'=>'DECIMAL','constraint'=>'18,6'],
                'unit_value'=>['type'=>'DECIMAL','constraint'=>'18,6'],
                'discount'=>['type'=>'DECIMAL','constraint'=>'18,6','default'=>'0'],
                'original_discount'=>['type'=>'DECIMAL','constraint'=>'18,6','default'=>'0'],
                'subtotal'=>['type'=>'DECIMAL','constraint'=>'18,6'],
                'transferred_tax_total'=>['type'=>'DECIMAL','constraint'=>'18,6','default'=>'0'],
                'withheld_tax_total'=>['type'=>'DECIMAL','constraint'=>'18,6','default'=>'0'],
                'total'=>['type'=>'DECIMAL','constraint'=>'18,6'],
                'taxes_json'=>['type'=>'LONGTEXT'],
                'created_at'=>['type'=>'DATETIME'],
                'updated_at'=>['type'=>'DATETIME'],
                'deleted'=>['type'=>'TINYINT','constraint'=>1,'default'=>0],
            ]);
            $forge->addKey('id', true);
            $forge->addKey(['fiscal_credit_note_id','deleted']);
            $forge->addForeignKey('fiscal_credit_note_id','fiscal_credit_notes','id','CASCADE','RESTRICT','fk_cn_external_item_note');
            $forge->createTable('fiscal_credit_note_external_items');
        } elseif (! $schema->columnExists('fiscal_credit_note_external_items', 'original_discount')) {
            $forge->addColumn('fiscal_credit_note_external_items', ['original_discount'=>['type'=>'DECIMAL','constraint'=>'18,6','default'=>'0']]);
        }

        return $this->verify();
    }

    public function verify(): array
    {
        $schema = new PhysicalSchemaInspector($this->db, (string) $this->db->DBPrefix);
        $required = [
            'fiscal_documents'=>['invoice_id'],
            'fiscal_credit_notes'=>['source_fiscal_document_id','source_invoice_id','source_kind','source_external_uuid','source_environment','source_request_key','source_declared_available','source_snapshot_json'],
            'fiscal_document_relations'=>['related_document_id','related_uuid'],
            'fiscal_credit_note_external_items'=>['fiscal_credit_note_id','line_number','product_id','original_quantity','original_discount','taxes_json'],
        ];
        $missing = [];
        foreach ($required as $table => $columns) {
            if (! $schema->tableExists($table)) { $missing[] = 'table:' . $table; continue; }
            foreach ($columns as $column) if (! $schema->columnExists($table, $column)) $missing[] = $table . '.' . $column;
        }
        if ($missing !== []) throw new RuntimeException('EXTERNAL_CREDIT_NOTE_SCHEMA_INCOMPLETE:' . implode(',', $missing));
        $nullable = [
            'fiscal_documents'=>['invoice_id'],
            'fiscal_credit_notes'=>['source_fiscal_document_id','source_invoice_id','source_external_uuid','source_environment','source_request_key','source_declared_available','source_snapshot_json'],
            'fiscal_document_relations'=>['related_document_id','related_uuid'],
        ];
        $invalidNullability = [];
        foreach ($nullable as $table => $columns) foreach ($columns as $column) {
            $meta=$this->columnMetadata($table,$column);
            if (!$meta||!$meta['nullable']) $invalidNullability[]=$table.'.'.$column;
        }
        if ($invalidNullability !== []) throw new RuntimeException('EXTERNAL_CREDIT_NOTE_NULLABILITY_INCOMPATIBLE:' . implode(',', $invalidNullability));
        foreach ([['fiscal_credit_notes','source_external_uuid',36],['fiscal_credit_notes','source_request_key',36],['fiscal_document_relations','related_uuid',36]] as [$table,$column,$length]) {
            $meta=$this->columnMetadata($table,$column);
            if ((int)($meta['length']??0)!==$length) throw new RuntimeException('EXTERNAL_CREDIT_NOTE_COLUMN_LENGTH_INCOMPATIBLE:'.$table.'.'.$column);
        }
        if(!$this->hasForeignKey('fiscal_credit_note_external_items','fiscal_credit_note_id','fiscal_credit_notes','id'))throw new RuntimeException('EXTERNAL_CREDIT_NOTE_EXTERNAL_ITEMS_FK_MISSING');
        foreach (['uq_cn_source_request'=>['source_request_key'],'idx_cn_external_source'=>['source_external_uuid','source_environment']] as $index=>$expectedColumns) {
            if($this->indexColumns('fiscal_credit_notes',$index)!==$expectedColumns)throw new RuntimeException('EXTERNAL_CREDIT_NOTE_INDEX_INCOMPATIBLE:'.$index);
        }
        return ['verified'=>true,'tables'=>array_keys($required)];
    }

    public function inspect(): array
    {
        try{return ['ready'=>true,'schema'=>$this->verify(),'blockers'=>[]];}
        catch(RuntimeException $error){return ['ready'=>false,'schema'=>null,'blockers'=>[$error->getMessage()]];}
    }

    private function ensureIndex(string $table, string $name, array $columns, bool $unique): void
    {
        $physical=$this->db->prefixTable($table);
        $rows=$this->db->query('SELECT column_name FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=? ORDER BY seq_in_index',[$physical,$name])->getResultArray();
        $actual=array_map(static fn(array$row):string=>(string)$row['column_name'],$rows);
        if($actual!==[]) {
            if($actual!==$columns)throw new RuntimeException('EXTERNAL_CREDIT_NOTE_INDEX_INCOMPATIBLE:'.$name);
            return;
        }
        $parts=array_map(fn(string$column):string=>$this->db->protectIdentifiers($column),$columns);
        $this->db->query('ALTER TABLE '.$this->db->protectIdentifiers($physical).' ADD '.($unique?'UNIQUE ':'').'INDEX '.$this->db->protectIdentifiers($name).' ('.implode(',',$parts).')');
    }

    private function columnMetadata(string$table,string$column):?array
    {
        if($this->db->DBDriver==='SQLite3'){
            $rows=$this->db->query('PRAGMA table_info('.$this->db->protectIdentifiers($this->db->prefixTable($table)).')')->getResultArray();
            foreach($rows as$row)if((string)$row['name']===$column){$length=0;if(preg_match('/\((\d+)\)/',(string)$row['type'],$m))$length=(int)$m[1];return['nullable'=>(int)$row['notnull']===0,'length'=>$length];}return null;
        }
        $row=$this->db->query('SELECT is_nullable,character_maximum_length FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?',[$this->db->prefixTable($table),$column])->getRow();
        return$row?['nullable'=>strtoupper((string)$row->is_nullable)==='YES','length'=>(int)($row->character_maximum_length??0)]:null;
    }

    private function indexColumns(string$table,string$name):array
    {
        if($this->db->DBDriver==='SQLite3'){
            $found=false;foreach($this->db->query('PRAGMA index_list('.$this->db->protectIdentifiers($this->db->prefixTable($table)).')')->getResultArray()as$row)if((string)$row['name']===$name)$found=true;
            if(!$found)return[];$rows=$this->db->query('PRAGMA index_info('.$this->db->protectIdentifiers($name).')')->getResultArray();return array_map(static fn(array$row):string=>(string)$row['name'],$rows);
        }
        $rows=$this->db->query('SELECT column_name FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=? ORDER BY seq_in_index',[$this->db->prefixTable($table),$name])->getResultArray();return array_map(static fn(array$row):string=>(string)$row['column_name'],$rows);
    }

    private function hasForeignKey(string$table,string$column,string$target,string$targetColumn):bool
    {
        if($this->db->DBDriver==='SQLite3')foreach($this->db->query('PRAGMA foreign_key_list('.$this->db->protectIdentifiers($this->db->prefixTable($table)).')')->getResultArray()as$row)if((string)$row['from']===$column&&(string)$row['table']===$this->db->prefixTable($target)&&(string)$row['to']===$targetColumn)return true;
        if($this->db->DBDriver!=='SQLite3')return(bool)$this->db->query('SELECT 1 FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name=? AND column_name=? AND referenced_table_name=? AND referenced_column_name=? LIMIT 1',[$this->db->prefixTable($table),$column,$this->db->prefixTable($target),$targetColumn])->getRow();
        return false;
    }
}
