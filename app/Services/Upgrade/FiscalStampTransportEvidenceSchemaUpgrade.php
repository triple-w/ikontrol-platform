<?php

declare(strict_types=1);

namespace App\Services\Upgrade;

use App\Services\Upgrade\Legacy\PhysicalSchemaInspector;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use RuntimeException;

/** Canonical directed upgrade for nullable PAC transport evidence. */
final class FiscalStampTransportEvidenceSchemaUpgrade
{
    private const FIELDS = [
        'pac_endpoint'=>['type'=>'VARCHAR','constraint'=>255,'null'=>true,'after'=>'operation'],
        'transport_opened_at'=>['type'=>'DATETIME','null'=>true,'after'=>'sent_at'],
        'request_sent'=>['type'=>'TINYINT','constraint'=>1,'null'=>true,'default'=>null,'after'=>'transport_opened_at'],
        'request_sent_confirmed_at'=>['type'=>'DATETIME','null'=>true,'after'=>'request_sent'],
        'response_received_at'=>['type'=>'DATETIME','null'=>true,'after'=>'request_sent_confirmed_at'],
    ];

    public function __construct(private BaseConnection $db)
    {
    }

    public function inspect(): array
    {
        $schema=new PhysicalSchemaInspector($this->db,(string)$this->db->DBPrefix);
        if(!$schema->tableExists('fiscal_stamp_attempts'))return['ready'=>false,'missing_table'=>true,'missing_columns'=>array_keys(self::FIELDS),'invalid_columns'=>[]];
        $missing=[];$invalid=[];
        foreach(self::FIELDS as$name=>$definition){
            if(!$schema->columnExists('fiscal_stamp_attempts',$name)){$missing[]=$name;continue;}
            $column=$this->column($name);if(!$this->matches($name,$definition,$column))$invalid[]=$name;
        }
        return['ready'=>$missing===[]&&$invalid===[],'missing_table'=>false,'missing_columns'=>$missing,'invalid_columns'=>$invalid];
    }

    public function apply(): array
    {
        $before=$this->inspect();if($before['ready'])return$this->verify();
        if($before['missing_table'])throw new RuntimeException('FISCAL_STAMP_TRANSPORT_PREREQUISITE_MISSING:fiscal_stamp_attempts');
        if($before['invalid_columns']!==[])throw new RuntimeException('FISCAL_STAMP_TRANSPORT_COLUMN_INCOMPATIBLE:'.implode(',',$before['invalid_columns']));
        foreach(['operation','sent_at']as$required)if(!(new PhysicalSchemaInspector($this->db,(string)$this->db->DBPrefix))->columnExists('fiscal_stamp_attempts',$required))throw new RuntimeException('FISCAL_STAMP_TRANSPORT_PREREQUISITE_MISSING:'.$required);
        if(!in_array((string)$this->db->DBDriver,['MySQLi','MySQL'],true))throw new RuntimeException('FISCAL_STAMP_TRANSPORT_UPGRADE_REQUIRES_MYSQL_COMPATIBLE_DDL');
        $group=trim((string)$this->db->DBGroup);$forge=Database::forge($group!==''?$group:null);
        foreach(self::FIELDS as$name=>$definition)if(in_array($name,$before['missing_columns'],true))$forge->addColumn('fiscal_stamp_attempts',[$name=>$definition]);
        return$this->verify();
    }

    public function verify(): array
    {
        $state=$this->inspect();if(!$state['ready'])throw new RuntimeException('FISCAL_STAMP_TRANSPORT_SCHEMA_INCOMPLETE:'.implode(',',array_merge($state['missing_columns'],$state['invalid_columns'])));
        return['verified'=>true,'columns'=>array_keys(self::FIELDS)];
    }

    private function column(string$name):?array
    {
        if($this->db->DBDriver==='SQLite3'){
            $rows=$this->db->query('PRAGMA table_info('.$this->db->protectIdentifiers($this->db->prefixTable('fiscal_stamp_attempts')).')')->getResultArray();
            foreach($rows as$row)if((string)$row['name']===$name)return['type'=>(string)$row['type'],'nullable'=>(int)$row['notnull']===0,'default'=>$row['dflt_value']];
            return null;
        }
        $row=$this->db->query('SELECT data_type,column_type,is_nullable,column_default,character_maximum_length FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?',[$this->db->prefixTable('fiscal_stamp_attempts'),$name])->getRowArray();
        if(!$row)return null;return['type'=>strtolower((string)$row['data_type']),'column_type'=>strtolower((string)$row['column_type']),'nullable'=>strtoupper((string)$row['is_nullable'])==='YES','default'=>$row['column_default'],'length'=>(int)($row['character_maximum_length']??0)];
    }

    private function matches(string$name,array$definition,?array$column):bool
    {
        if($column===null||!$column['nullable'])return false;
        $type=strtolower((string)$column['type']);$base=preg_replace('/\(.*/','',$type)?:$type;$length=(int)($column['length']??(preg_match('/\((\d+)\)/',$type,$m)?$m[1]:0));
        if($name==='pac_endpoint')return in_array($base,['varchar','text','mediumtext','longtext'],true)&&($base!=='varchar'||$length>=255);
        if($name==='request_sent')return in_array($base,['tinyint','integer'],true)&&($column['default']===null||strtolower((string)$column['default'])==='null');
        return in_array($type,['datetime','timestamp','text'],true);
    }
}
