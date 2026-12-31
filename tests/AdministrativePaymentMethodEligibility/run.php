<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';
helper(['plugin','general','date_time','currency','form']);

final class IsolatedPaymentMethodsModel extends App\Models\Payment_methods_model
{
    public function __construct($db)
    {
        $this->db = $db;
        $this->use_table('payment_methods');
    }
}

$db=db_connect();
if($db->DBDriver!=='SQLite3'||$db->database!==':memory:'){fwrite(STDERR,"BLOCKED: runner requires the in-memory SQLite test connection.\n");exit(2);}
$prefix=(string)$db->DBPrefix;
$tables=[
    'clients'=>'id INTEGER PRIMARY KEY,deleted INTEGER NOT NULL,company_name TEXT,currency_symbol TEXT',
    'payment_methods'=>'id INTEGER PRIMARY KEY AUTOINCREMENT,title TEXT NOT NULL,type TEXT NOT NULL,online_payable INTEGER NOT NULL,available_on_invoice INTEGER NULL,deleted INTEGER NOT NULL,sort INTEGER NOT NULL,settings TEXT,minimum_payment_amount TEXT,default_financial_account_id INTEGER',
    'financial_accounts'=>'id INTEGER PRIMARY KEY,deleted INTEGER NOT NULL,is_active INTEGER NOT NULL,currency TEXT NOT NULL',
    'invoice_payments'=>'id INTEGER PRIMARY KEY AUTOINCREMENT,client_id INTEGER,invoice_id INTEGER NULL,payment_method_id INTEGER,destination_financial_account_id INTEGER,amount TEXT,status TEXT,deleted INTEGER,payment_date TEXT,reference TEXT,note TEXT,created_by INTEGER NULL,created_at TEXT',
    'financial_account_movements'=>'id INTEGER PRIMARY KEY AUTOINCREMENT,financial_account_id INTEGER,direction TEXT,amount TEXT,movement_date TEXT,reference_type TEXT,reference_id INTEGER,movement_role TEXT,description TEXT NULL,is_active INTEGER,updated_at TEXT,created_by INTEGER NULL,created_at TEXT,reversed_movement_id INTEGER NULL',
    'client_wallet'=>'id INTEGER PRIMARY KEY AUTOINCREMENT,client_id INTEGER,amount TEXT,deleted INTEGER',
    'fiscal_payment_method_mappings'=>'id INTEGER PRIMARY KEY AUTOINCREMENT,payment_method_id INTEGER,sat_payment_form_code TEXT,is_active INTEGER,created_by INTEGER NULL,created_at TEXT,updated_at TEXT',
    'sat_payment_forms'=>'code TEXT PRIMARY KEY,name TEXT,is_active INTEGER'
];
foreach($tables as$name=>$schema)$db->query('CREATE TABLE '.$db->protectIdentifiers($prefix.$name).' ('.$schema.')');
$db->table('clients')->insert(['id'=>1,'deleted'=>0,'company_name'=>'QA synthetic','currency_symbol'=>'$']);
$db->table('financial_accounts')->insert(['id'=>1,'deleted'=>0,'is_active'=>1,'currency'=>'MXN']);
$db->table('sat_payment_forms')->insert(['code'=>'03','name'=>'Transferencia','is_active'=>1]);
foreach([
    ['id'=>1,'title'=>'Transferencia manual 0','type'=>'bank','online_payable'=>0,'available_on_invoice'=>0,'deleted'=>0,'sort'=>1,'settings'=>serialize([])],
    ['id'=>2,'title'=>'Manual NULL','type'=>'cash','online_payable'=>0,'available_on_invoice'=>null,'deleted'=>0,'sort'=>2,'settings'=>serialize([])],
    ['id'=>3,'title'=>'Online eligible','type'=>'stripe','online_payable'=>1,'available_on_invoice'=>1,'deleted'=>0,'sort'=>3,'settings'=>serialize([])],
    ['id'=>4,'title'=>'Online disabled','type'=>'stripe','online_payable'=>1,'available_on_invoice'=>0,'deleted'=>0,'sort'=>4,'settings'=>serialize([])],
    ['id'=>5,'title'=>'Deleted manual','type'=>'bank','online_payable'=>0,'available_on_invoice'=>1,'deleted'=>1,'sort'=>5,'settings'=>serialize([])],
    ['id'=>6,'title'=>'Wallet disabled','type'=>'client_wallet','online_payable'=>0,'available_on_invoice'=>0,'deleted'=>0,'sort'=>6,'settings'=>serialize(['enable_client_wallet'=>'0'])],
] as$row)$db->table('payment_methods')->insert($row);
$db->table('client_wallet')->insert(['client_id'=>1,'amount'=>'100.00','deleted'=>0]);

$pass=0;$fail=0;
$check=static function(bool$ok,string$label)use(&$pass,&$fail):void{echo($ok?'[PASS] ':'[FAIL] ').$label.PHP_EOL;$ok?$pass++:$fail++;};
$throws=static function(callable$fn):bool{try{$fn();return false;}catch(Throwable){return true;}};
$GLOBALS['hooks']=new class{public function apply_filters($name,$value){return$value;}};

$model=new IsolatedPaymentMethodsModel($db);
$filtered=$model->get_details(['id'=>1,'online_payable'=>0,'available_on_invoice'=>0])->getResultArray();
$check(count($filtered)===1&&(int)$filtered[0]['id']===1,'get_details combina id, online_payable=0 y available_on_invoice=0.');
$model=new IsolatedPaymentMethodsModel($db);
$manual=json_decode($model->get_payment_methods_dropdown(true),true);
$manualIds=array_map(static fn(array$row):int=>(int)$row['id'],$manual);
$check(in_array(1,$manualIds,true)&&in_array(2,$manualIds,true)&&!in_array(3,$manualIds,true)&&!in_array(4,$manualIds,true)&&!in_array(5,$manualIds,true)&&!in_array(6,$manualIds,true),'Dropdown manual incluye métodos manuales aunque available_on_invoice sea NULL y excluye online, eliminados y wallet deshabilitado.');
$reportIds=array_map(static fn($row):int=>(int)$row->id,$model->get_administrative_payment_methods());
$check($reportIds===[1,2,3],'Criterio compartido del reporte incluye manuales y online habilitado, omite online deshabilitado, eliminados y wallet inactivo.');
$check(App\Models\Payment_methods_model::supportsAdministrativeReceipt((object)['deleted'=>0,'online_payable'=>0,'type'=>'bank'])&&!App\Models\Payment_methods_model::supportsAdministrativeReceipt((object)['deleted'=>0,'online_payable'=>1,'available_on_invoice'=>0,'type'=>'stripe'])&&!App\Models\Payment_methods_model::supportsAdministrativeReceipt((object)['deleted'=>1,'online_payable'=>0,'type'=>'bank']),'Criterio compartido acepta método manual activo y conserva exclusión de online no disponible y eliminados.');
$db->table('payment_methods')->where('id',6)->update(['settings'=>serialize(['enable_client_wallet'=>'1'])]);
$manualEnabled=json_decode($model->get_payment_methods_dropdown(true),true);
$check(in_array(6,array_map(static fn(array$row):int=>(int)$row['id'],$manualEnabled),true),'Dropdown incluye la cartera cuando la configuración la habilita.');
$walletRows=$model->get_administrative_payment_methods();
$check(in_array(6,array_map(static fn($row):int=>(int)$row->id,$walletRows),true),'El reporte considera la cartera cuando está habilitada.');

$service=new App\Services\AdministrativePaymentService($db);
$save=static fn(int$method,string$amount='50.00')=>$service->save(['client_id'=>1,'invoice_id'=>null,'payment_date'=>'2026-12-30','payment_method_id'=>$method,'destination_financial_account_id'=>1,'amount'=>$amount,'created_by'=>1,'created_at'=>get_current_utc_time()]);
$payment0=$save(1);$paymentNull=$save(2);
$check($db->table('invoice_payments')->whereIn('id',[$payment0,$paymentNull])->countAllResults()===2&&$db->table('financial_account_movements')->where('reference_type','invoice_payment')->whereIn('reference_id',[$payment0,$paymentNull])->where('movement_role','original')->countAllResults()===2,'Transferencia manual con flag 0 y método NULL guardan un pago y un movimiento cada uno.');
$onlinePayment=$save(3);
$check($db->table('invoice_payments')->where('id',$onlinePayment)->countAllResults()===1&&$throws(static fn()=>$save(4))&&$throws(static fn()=>$save(5)),'La ruta online existente conserva métodos habilitados y rechaza online deshabilitado y método eliminado.');
$db->table('payment_methods')->where('id',6)->update(['settings'=>serialize(['enable_client_wallet'=>'0'])]);
$disabledWallet=$throws(static fn()=>$save(6));
$db->table('payment_methods')->where('id',6)->update(['settings'=>serialize(['enable_client_wallet'=>'1'])]);
$insufficientWallet=$throws(static fn()=>$save(6,'101.00'));$walletPayment=$save(6,'60.00');
$check($disabledWallet&&$insufficientWallet&&$db->table('invoice_payments')->where('id',$walletPayment)->countAllResults()===1,'Wallet respeta enable_client_wallet y saldo antes de registrar.');
$db->table('payment_methods')->where('id',6)->update(['settings'=>serialize(['enable_client_wallet'=>'0'])]);
$mapping=new App\Services\Fiscal\FiscalPaymentMethodReadinessService($db);
$missing=$mapping->forMethod(1);
$check($missing['status']==='MAPPING_MISSING'&&$missing['ready']===false,'La falta de mapping SAT queda como blocker fiscal del método, no del pago administrativo.');
$overview=$mapping->inspect();
$overviewIds=array_map(static fn(array$row):int=>(int)$row['payment_method_id'],$overview['methods']);
$check($overview['global_blocking']===false&&in_array(1,$overviewIds,true)&&in_array(3,$overviewIds,true)&&!in_array(4,$overviewIds,true)&&!in_array(5,$overviewIds,true)&&!in_array(6,$overviewIds,true),'Readiness informa métodos manuales activos y online disponibles, sin falsos blockers de gateways/wallet deshabilitados o eliminados.');
$db->table('fiscal_payment_method_mappings')->insert(['payment_method_id'=>1,'sat_payment_form_code'=>'03','is_active'=>1,'created_at'=>get_current_utc_time(),'updated_at'=>get_current_utc_time()]);
$ready=$mapping->forMethod(1);
$check($ready['ready']===true&&$ready['sat_payment_form_code']==='03','Método manual con mapping SAT activo queda listo para su documento fiscal.');
$db->table('fiscal_payment_method_mappings')->insert(['payment_method_id'=>5,'sat_payment_form_code'=>'03','is_active'=>1,'created_at'=>get_current_utc_time(),'updated_at'=>get_current_utc_time()]);
$historical=$mapping->forMethod(5);
$check($historical['ready']===true,'Un mapping válido de método histórico se conserva para preparación fiscal aunque el método eliminado no admite pagos nuevos.');
$onlineMapping=$mapping->forMethod(3);
$check($onlineMapping['status']==='MAPPING_MISSING','La evaluación fiscal de métodos en línea no altera su elegibilidad de registro.');

echo 'TOTAL PASS='.$pass.' FAIL='.$fail.PHP_EOL;
exit($fail?1:0);
