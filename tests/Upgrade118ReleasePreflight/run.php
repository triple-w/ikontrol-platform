<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Services\Fiscal\SatCatalogInfrastructureService;
use App\Services\Upgrade\ExternalCreditNoteSourceSchemaUpgrade;
use App\Services\Upgrade\FiscalStampTransportEvidenceSchemaUpgrade;
use App\Services\Upgrade\InstanceUpgradeService;
use Config\Database;

$passed=0;$failed=0;
$check=static function(bool$ok,string$message)use(&$passed,&$failed):void{echo($ok?'[PASS] ':'[FAIL] ').$message.PHP_EOL;$ok?$passed++:$failed++;};
$db=Database::connect(['DSN'=>'','hostname'=>'127.0.0.1','username'=>'','password'=>'','database'=>':memory:','DBDriver'=>'SQLite3','DBPrefix'=>'qa_upgrade118_','pConnect'=>false,'DBDebug'=>true,'charset'=>'utf8','cacheOn'=>false,'port'=>0],false);

$db->query('CREATE TABLE qa_upgrade118_app_schema_versions(id INTEGER PRIMARY KEY AUTOINCREMENT,version TEXT,description TEXT,applied_at TEXT)');
$db->table('app_schema_versions')->insert(['version'=>'ikontrol-1.1.7','description'=>'fixture','applied_at'=>'2026-12-30 00:00:00']);
$upgrade=new InstanceUpgradeService($db);$plan=$upgrade->plan();
$check($plan['compatible']&&($plan['packages'][0]['steps']??[])===['fiscal_stamp_transport_schema','sat_catalog_schema','external_credit_note_schema','fiscal_stamp_transport_verify','sat_catalog_verify','external_credit_note_verify','release_118_preflight','record_version'],'Plan 1.1.8 ordena las tres familias de esquema y el preflight antes del versionado.');
$incomplete=$upgrade->inspectReleasePreflight();
$check($incomplete['status']==='UPGRADE_REQUIRED'&&count($incomplete['components'])===3&&count(array_filter($incomplete['components'],static fn(array$component):bool=>empty($component['ready'])))===3,'Instancia 1.1.7 con gaps informa upgrade requerido sin invalidar la versión actual.');
$runStep=(new ReflectionClass($upgrade))->getMethod('runStep');$runStep->setAccessible(true);$blocked=false;try{$runStep->invoke($upgrade,'release_118_preflight',[]);}catch(Throwable){$blocked=true;}
$check($blocked&&(new App\Services\Instance\InstanceVersionService($db))->current()==='1.1.7','Preflight incompleto falla antes de record_version y preserva la versión registrada.');

$db->query('CREATE TABLE qa_upgrade118_fiscal_stamp_attempts(id INTEGER PRIMARY KEY,operation TEXT,sent_at DATETIME,pac_endpoint VARCHAR(255) NULL,transport_opened_at DATETIME NULL,request_sent TINYINT(1) NULL DEFAULT NULL,request_sent_confirmed_at DATETIME NULL,response_received_at DATETIME NULL)');
$db->query('CREATE TABLE qa_upgrade118_sat_product_service_keys(id INTEGER PRIMARY KEY,code TEXT,is_active INTEGER,description TEXT,normalized_description VARCHAR(600) NULL)');
$db->query('CREATE TABLE qa_upgrade118_sat_unit_keys(id INTEGER PRIMARY KEY,code TEXT,is_active INTEGER,name TEXT,description TEXT,normalized_description VARCHAR(600) NULL)');
$db->query('CREATE INDEX idx_sat_active_code ON qa_upgrade118_sat_product_service_keys(is_active,code)');
$db->query('CREATE INDEX idx_sat_active_normalized_description ON qa_upgrade118_sat_product_service_keys(is_active,normalized_description)');
$db->query('CREATE INDEX idx_unit_active_code ON qa_upgrade118_sat_unit_keys(is_active,code)');
$db->query('CREATE INDEX idx_unit_active_normalized_description ON qa_upgrade118_sat_unit_keys(is_active,normalized_description)');
$db->query('CREATE TABLE qa_upgrade118_sat_catalog_installations(id INTEGER PRIMARY KEY,catalog_name VARCHAR(80) NOT NULL,source VARCHAR(255) NOT NULL,source_version VARCHAR(120) NOT NULL,source_checksum CHAR(64) NOT NULL,source_generated_at DATETIME NULL,installed_at DATETIME NOT NULL,row_count INTEGER NOT NULL,active_row_count INTEGER NOT NULL,metadata_json TEXT NULL,created_at DATETIME NULL,updated_at DATETIME NULL)');
$db->query('CREATE UNIQUE INDEX uq_sat_catalog_installations_name ON qa_upgrade118_sat_catalog_installations(catalog_name)');
$db->query('CREATE TABLE qa_upgrade118_fiscal_documents(id INTEGER PRIMARY KEY,invoice_id INTEGER NULL)');
$db->query('CREATE TABLE qa_upgrade118_fiscal_credit_notes(id INTEGER PRIMARY KEY,source_fiscal_document_id INTEGER NULL,source_invoice_id INTEGER NULL,source_kind VARCHAR(12) NOT NULL DEFAULT "internal",source_external_uuid CHAR(36) NULL,source_environment VARCHAR(20) NULL,source_request_key CHAR(36) NULL,source_declared_available DECIMAL(18,6) NULL,source_snapshot_json TEXT NULL)');
$db->query('CREATE UNIQUE INDEX uq_cn_source_request ON qa_upgrade118_fiscal_credit_notes(source_request_key)');
$db->query('CREATE INDEX idx_cn_external_source ON qa_upgrade118_fiscal_credit_notes(source_external_uuid,source_environment)');
$db->query('CREATE TABLE qa_upgrade118_fiscal_document_relations(id INTEGER PRIMARY KEY,related_document_id INTEGER NULL,related_uuid CHAR(36) NULL)');
$db->query('CREATE TABLE qa_upgrade118_fiscal_credit_note_items(id INTEGER PRIMARY KEY)');
$db->query('CREATE TABLE qa_upgrade118_fiscal_credit_note_external_items(id INTEGER PRIMARY KEY,fiscal_credit_note_id INTEGER NOT NULL,line_number INTEGER,product_id INTEGER,original_quantity DECIMAL(18,6),original_discount DECIMAL(18,6),taxes_json TEXT,FOREIGN KEY(fiscal_credit_note_id) REFERENCES qa_upgrade118_fiscal_credit_notes(id))');

$transport=new FiscalStampTransportEvidenceSchemaUpgrade($db);$sat=new SatCatalogInfrastructureService($db);$external=new ExternalCreditNoteSourceSchemaUpgrade($db);
$states=[$transport->inspect(),$sat->inspect(),$external->inspect()];
$check($states[0]['ready']&&$states[1]['ready']&&$states[2]['ready'],'Los inspectores aceptan el esquema sintético completo con tipos, nulabilidad, índices y FK esperados. '.json_encode($states));
$satApply=[];$idempotent=false;try{$transport->apply();$transport->apply();$satApply=$sat->apply();$sat->apply();$idempotent=$external->apply()['verified']&&$external->apply()['verified'];}catch(Throwable$error){echo '[INFO] Runner apply fixture: '.$error->getMessage().PHP_EOL;}
$check($idempotent,'Servicios dirigidos son idempotentes ante esquema completo.');
$check(($satApply['ready']??false)===true&&($satApply['verified']??false)===true,'apply() conserva la clave ready requerida por FiscalInstallationInitializerService e incluye verificación.');
$db->table('app_schema_versions')->insert(['version'=>'ikontrol-1.1.8','description'=>'fixture-complete','applied_at'=>'2026-12-30 00:00:00']);
$ready=(new InstanceUpgradeService($db))->inspectReleasePreflight();
$check($ready['status']==='READY'&&$ready['blockers']===[],'Preflight devuelve READY únicamente con versión y los tres verificadores completos.');
$currentUpgrade=new InstanceUpgradeService($db);
$db->query('DROP TABLE qa_upgrade118_fiscal_stamp_attempts');$gap=$currentUpgrade->inspectReleasePreflight();$check($gap['status']==='BLOCKED'&&count(array_filter($gap['components'],static fn(array$c):bool=>empty($c['ready'])))===1&&str_contains(implode(' ',$gap['blockers']),'transport_evidence:required table is missing'),'Versión 1.1.8 bloquea exclusivamente ante transporte incompleto y detalla el gap.');
$db->query('CREATE TABLE qa_upgrade118_fiscal_stamp_attempts(id INTEGER PRIMARY KEY,operation TEXT,sent_at DATETIME,pac_endpoint VARCHAR(255) NULL,transport_opened_at DATETIME NULL,request_sent TINYINT(1) NULL DEFAULT NULL,request_sent_confirmed_at DATETIME NULL,response_received_at DATETIME NULL)');
$db->query('DROP TABLE qa_upgrade118_sat_catalog_installations');$gap=$currentUpgrade->inspectReleasePreflight();$check($gap['status']==='BLOCKED'&&count(array_filter($gap['components'],static fn(array$c):bool=>empty($c['ready'])))===1&&str_contains(implode(' ',$gap['blockers']),'sat_catalog:missing table:sat_catalog_installations'),'Versión 1.1.8 bloquea exclusivamente ante catálogo SAT incompleto y detalla el gap.');
$db->query('CREATE TABLE qa_upgrade118_sat_catalog_installations(id INTEGER PRIMARY KEY,catalog_name VARCHAR(80) NOT NULL,source VARCHAR(255) NOT NULL,source_version VARCHAR(120) NOT NULL,source_checksum CHAR(64) NOT NULL,source_generated_at DATETIME NULL,installed_at DATETIME NOT NULL,row_count INTEGER NOT NULL,active_row_count INTEGER NOT NULL,metadata_json TEXT NULL,created_at DATETIME NULL,updated_at DATETIME NULL)');$db->query('CREATE UNIQUE INDEX uq_sat_catalog_installations_name ON qa_upgrade118_sat_catalog_installations(catalog_name)');
$db->query('DROP INDEX uq_cn_source_request');$gap=$currentUpgrade->inspectReleasePreflight();$check($gap['status']==='BLOCKED'&&count(array_filter($gap['components'],static fn(array$c):bool=>empty($c['ready'])))===1&&str_contains(implode(' ',$gap['blockers']),'external_credit_notes:EXTERNAL_CREDIT_NOTE_INDEX_INCOMPATIBLE:uq_cn_source_request'),'Versión 1.1.8 bloquea exclusivamente ante notas externas incompletas y detalla el gap.');
$db->query('CREATE UNIQUE INDEX uq_cn_source_request ON qa_upgrade118_fiscal_credit_notes(source_request_key)');
$historical=$currentUpgrade->inspectReleasePreflight('1.1.0');$check($historical['status']==='BLOCKED'&&!$historical['plan']['compatible'],'Preflight nunca marca READY un destino histórico incompatible con la versión actual.');

echo 'TOTAL PASS='.$passed.' FAIL='.$failed.PHP_EOL;exit($failed===0?0:1);
