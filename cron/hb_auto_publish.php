<?php
declare(strict_types=1);
// Her 15 dakikada bir çağrılabilir; her mağaza en fazla HB_AUTO_PUBLISH_MINUTES (varsayılan 180) dakikada bir çalışır.
// Trendyol'da satışta, stokta ve Hepsiburada'ya henüz gitmemiş ürünleri küçük partilerle gönderir.
// --dry: yalnız sayar, göndermez. --store=14: tek mağaza.
// Yalnız .env HB_AUTO_PUBLISH_STORES içindeki mağazalar (varsayılan: hiçbiri). Ayrıntı: App\Services\Publish\HepsiburadaAutoPublish.
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
@set_time_limit(0);ini_set('memory_limit','512M');
$lock=fopen(sys_get_temp_dir().'/trendmax-hb-auto-publish-'.sha1(dirname(__DIR__)).'.lock','c');
if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))exit;
define('BASE_PATH',dirname(__DIR__));require BASE_PATH.'/public/index.php';
$container=$GLOBALS['container'];
$opts=getopt('',['force','dry','store::']);
$enabled=App\Services\Publish\HepsiburadaAutoPublish::stores();
// --dry --store=14 açılmamış mağazada da sayar (göndermez).
if(isset($opts['store']))$enabled=isset($opts['dry'])?[(int)$opts['store']]:array_values(array_intersect($enabled,[(int)$opts['store']]));
if($enabled===[])exit;
$db=$container->get(App\Core\Database::class);$tenant=$container->get(App\Core\TenantContext::class);$deadline=microtime(true)+240;
$marks=implode(',',array_fill(0,count($enabled),'?'));
foreach($db->fetchAll("SELECT id FROM stores WHERE status='active' AND id IN ($marks) ORDER BY id",$enabled) as$store){
    if(microtime(true)>$deadline-30)break;
    $tenant->setStoreId((int)$store['id']);
    try{$result=['ok'=>true,'result'=>$container->get(App\Services\Publish\HepsiburadaAutoPublish::class)->tick($deadline-30,isset($opts['force']),isset($opts['dry']))];}
    catch(Throwable $e){$result=['ok'=>false,'error'=>$e->getMessage()];}
    finally{$tenant->clear();}
    if(($result['result']['skipped']??'')!=='not_due')echo json_encode(['at'=>date(DATE_ATOM),'store'=>$store['id'],'result'=>$result],JSON_UNESCAPED_UNICODE).PHP_EOL;
}
