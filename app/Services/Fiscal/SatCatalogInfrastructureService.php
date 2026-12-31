<?php

declare(strict_types=1);

namespace App\Services\Fiscal;

use CodeIgniter\Database\BaseConnection;
use RuntimeException;

/** Additive SAT catalog infrastructure for directed installs and upgrades. */
final class SatCatalogInfrastructureService
{
    public function __construct(private BaseConnection $db)
    {
    }

    public function inspect(): array
    {
        $missing = [];$columns=[];$indexes=[];
        foreach (['sat_product_service_keys', 'sat_unit_keys', 'sat_catalog_installations'] as $table) if (! $this->tableExists($table)) $missing[] = $table;
        foreach (['sat_product_service_keys', 'sat_unit_keys'] as $table) {
            if(!$this->tableExists($table))continue;$meta=$this->columnMetadata($table,'normalized_description');
            $base=$meta?strtolower((string)$meta['type']):'';$base=preg_replace('/\(.*/','',$base)?:$base;
            if(!$meta)$columns[]=$table.'.normalized_description';elseif(!$meta['nullable']||$base!=='varchar'||$meta['length']<600)$columns[]=$table.'.normalized_description:type_or_nullability';
            foreach(['idx_sat_active_code'=>['is_active','code'],'idx_sat_active_normalized_description'=>['is_active','normalized_description']]as$name=>$expected)if(!$this->hasIndexColumns($table,$expected))$indexes[]=$table.'.'.$name;
        }
        if ($this->tableExists('sat_unit_keys') && ! $this->unitDescriptionCapacityReady()) $columns[] = 'sat_unit_keys.description_capacity';
        if($this->tableExists('sat_catalog_installations')){foreach(['id','catalog_name','source','source_version','source_checksum','source_generated_at','installed_at','row_count','active_row_count','metadata_json','created_at','updated_at']as$column)if(!$this->columnExists('sat_catalog_installations',$column))$columns[]='sat_catalog_installations.'.$column;if($this->indexColumns('sat_catalog_installations','uq_sat_catalog_installations_name')!==['catalog_name'])$indexes[]='sat_catalog_installations.uq_sat_catalog_installations_name';}
        return ['ready' => $missing === [] && $columns === [] && $indexes===[], 'missing_tables' => $missing, 'missing_columns' => $columns,'invalid_indexes'=>$indexes];
    }

    public function verify():array{$state=$this->inspect();if(!$state['ready'])throw new RuntimeException('SAT_CATALOG_SCHEMA_INCOMPLETE:'.implode(',',array_merge($state['missing_tables'],$state['missing_columns'],$state['invalid_indexes'])));return['verified'=>true];}

    public function apply(): array
    {
        $state=$this->inspect();if($state['ready'])return['ready'=>true]+$this->verify()+['missing_tables'=>[],'missing_columns'=>[],'invalid_indexes'=>[]];if($this->db->DBDriver==='SQLite3')throw new RuntimeException('SAT_CATALOG_UPGRADE_REQUIRES_MYSQL_COMPATIBLE_DDL');foreach($state['missing_columns']as$gap)if(str_starts_with($gap,'sat_catalog_installations.'))throw new RuntimeException('SAT_CATALOG_INSTALLATION_SCHEMA_INCOMPATIBLE:'.$gap);
        foreach (['sat_product_service_keys', 'sat_unit_keys'] as $table) {
            if (! $this->tableExists($table)) throw new RuntimeException("SAT catalog prerequisite missing: {$table}");
        }
        if (! $this->tableExists('sat_catalog_installations')) {
            $this->db->query('CREATE TABLE ' . $this->q('sat_catalog_installations') . ' (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                catalog_name VARCHAR(80) NOT NULL,
                source VARCHAR(255) NOT NULL,
                source_version VARCHAR(120) NOT NULL,
                source_checksum CHAR(64) NOT NULL,
                source_generated_at DATETIME NULL,
                installed_at DATETIME NOT NULL,
                row_count INT UNSIGNED NOT NULL,
                active_row_count INT UNSIGNED NOT NULL,
                metadata_json TEXT NULL,
                created_at DATETIME NULL,
                updated_at DATETIME NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_sat_catalog_installations_name (catalog_name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci');
        }
        foreach (['sat_product_service_keys', 'sat_unit_keys'] as $table) {
            if (! $this->columnExists($table, 'normalized_description')) {
                $this->db->query('ALTER TABLE ' . $this->q($table) . ' ADD COLUMN normalized_description VARCHAR(600) NULL');
            }
            $description = $table === 'sat_unit_keys' ? "COALESCE(NULLIF(name,''),description,'')" : "COALESCE(description,'')";
            foreach ($this->db->query('SELECT id,' . $description . ' description FROM ' . $this->q($table) . ' WHERE normalized_description IS NULL')->getResultArray() as $row) {
                $this->db->table($table)->where('id', $row['id'])->update([
                    'normalized_description' => SatCatalogTextNormalizer::description((string) $row['description']),
                ]);
            }
            $this->addIndex($table, 'idx_sat_active_code', 'is_active,code');
            $this->addIndex($table, 'idx_sat_active_normalized_description', 'is_active,normalized_description');
        }
        if (! $this->unitDescriptionCapacityReady() && $this->db->DBDriver !== 'SQLite3') {
            $this->db->query('ALTER TABLE ' . $this->q('sat_unit_keys') . ' MODIFY COLUMN description TEXT NULL');
        }
        return ['ready'=>true]+$this->verify()+['missing_tables'=>[],'missing_columns'=>[],'invalid_indexes'=>[]];
    }

    private function tableExists(string $table): bool
    {
        if ($this->db->DBDriver === 'SQLite3') return (bool) $this->db->query('SELECT 1 FROM sqlite_master WHERE type=\'table\' AND name=? LIMIT 1', [$this->db->prefixTable($table)])->getRow();
        return (bool) $this->db->query('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=? LIMIT 1', [$this->db->prefixTable($table)])->getRow();
    }

    private function columnExists(string $table, string $column): bool
    {
        if ($this->db->DBDriver === 'SQLite3') {
            $physical = $this->db->protectIdentifiers($this->db->prefixTable($table));
            foreach ($this->db->query('PRAGMA table_info(' . $physical . ')')->getResultArray() as $row) if ((string) $row['name'] === $column) return true;
            return false;
        }
        return (bool) $this->db->query('SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=? LIMIT 1', [$this->db->prefixTable($table), $column])->getRow();
    }

    private function addIndex(string $table, string $name, string $columns): void
    {
        if ($this->hasIndexColumns($table, array_map('trim', explode(',', $columns)))) return;
        if ($this->db->DBDriver === 'SQLite3') return;
        $exists = $this->db->query('SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=? LIMIT 1', [$this->db->prefixTable($table), $name])->getRow();
        if (! $exists) $this->db->query('ALTER TABLE ' . $this->q($table) . " ADD KEY {$name} ({$columns})");
    }

    private function columnMetadata(string$table,string$column):?array
    {
        if($this->db->DBDriver==='SQLite3'){$rows=$this->db->query('PRAGMA table_info('.$this->db->protectIdentifiers($this->db->prefixTable($table)).')')->getResultArray();foreach($rows as$row)if((string)$row['name']===$column){$length=0;if(preg_match('/\((\d+)\)/',(string)$row['type'],$m))$length=(int)$m[1];return['type'=>(string)$row['type'],'length'=>$length,'nullable'=>(int)$row['notnull']===0];}return null;}
        $row=$this->db->query('SELECT data_type,character_maximum_length,is_nullable FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?',[$this->db->prefixTable($table),$column])->getRow();return$row?['type'=>(string)$row->data_type,'length'=>(int)($row->character_maximum_length??0),'nullable'=>strtoupper((string)$row->is_nullable)==='YES']:null;
    }

    private function indexColumns(string$table,string$name):array
    {
        if($this->db->DBDriver==='SQLite3'){$found=false;foreach($this->db->query('PRAGMA index_list('.$this->db->protectIdentifiers($this->db->prefixTable($table)).')')->getResultArray()as$row)if((string)$row['name']===$name)$found=true;if(!$found)return[];$rows=$this->db->query('PRAGMA index_info('.$this->db->protectIdentifiers($name).')')->getResultArray();return array_map(static fn(array$row):string=>(string)$row['name'],$rows);}
        $rows=$this->db->query('SELECT column_name FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=? ORDER BY seq_in_index',[$this->db->prefixTable($table),$name])->getResultArray();return array_map(static fn(array$row):string=>(string)$row['column_name'],$rows);
    }

    private function hasIndexColumns(string$table,array$expected):bool
    {
        if($this->db->DBDriver==='SQLite3'){
            foreach($this->db->query('PRAGMA index_list('.$this->db->protectIdentifiers($this->db->prefixTable($table)).')')->getResultArray()as$row){$name=(string)$row['name'];$columns=$this->db->query('PRAGMA index_info('.$this->db->protectIdentifiers($name).')')->getResultArray();if(array_map(static fn(array$item):string=>(string)$item['name'],$columns)===$expected)return true;}
            return false;
        }
        $rows=$this->db->query('SELECT index_name,column_name FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? ORDER BY index_name,seq_in_index',[$this->db->prefixTable($table)])->getResultArray();$grouped=[];foreach($rows as$row)$grouped[(string)$row['index_name']][]=(string)$row['column_name'];foreach($grouped as$columns)if($columns===$expected)return true;return false;
    }

    private function unitDescriptionCapacityReady(): bool
    {
        if ($this->db->DBDriver === 'SQLite3') return true;
        $row=$this->db->query('SELECT DATA_TYPE,CHARACTER_MAXIMUM_LENGTH FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=? LIMIT 1',[$this->db->prefixTable('sat_unit_keys'),'description'])->getRow();
        if(!$row)return false;
        return in_array(strtolower((string)$row->DATA_TYPE),['text','mediumtext','longtext'],true)||(int)$row->CHARACTER_MAXIMUM_LENGTH>=600;
    }

    private function q(string $table): string
    {
        return $this->db->protectIdentifiers($this->db->prefixTable($table));
    }
}
