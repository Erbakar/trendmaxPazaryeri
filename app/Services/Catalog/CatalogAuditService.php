<?php
declare(strict_types=1);
namespace App\Services\Catalog;

use App\Core\Container;
use App\Models\{Marketplace,Product,CategoryMarketplaceMapping,StoreSetting};
use App\Services\{EntitlementService,PriceRuleEngine,ProductPublishService,XmlStockLinks,StockAvailability};
use App\Services\Import\XmlProfileImportService;
use App\Services\Marketplace\{TrendyolService,TrendyolProductRules};

/** Durable, opt-in reconciliation. Neither a partial feed nor an API acknowledgement proves a listing. */
final class CatalogAuditService
{
    public function __construct(private readonly Container $container,private readonly CatalogAuditRepository $repo,
        private readonly StoreSetting $settings,private readonly CatalogImageProbe $images) {}
    private function get(string $class): object { return $this->container->get($class); }
    /** New listings that passed every per-item check in this tick, sent together (see flushPublishQueue). */
    private array $publishQueue=[];
    private const PUBLISH_BATCH=25;
    /** Seconds spent per audit step in the current tick; written to storage/cache for diagnosis. */
    private array $timing=[];
    private function time(string $step,float $since): void
    {
        $this->timing[$step]['n']=($this->timing[$step]['n']??0)+1;
        $this->timing[$step]['s']=($this->timing[$step]['s']??0)+(microtime(true)-$since);
    }
    private function saveTiming(int $processed,float $started): void
    {
        if(!$this->timing)return;
        $file=BASE_PATH.'/storage/cache/catalog-audit-timing.json';
        $log=is_file($file)?(json_decode((string)file_get_contents($file),true)?:[]):[];
        $log[]=['at'=>date('Y-m-d H:i:s'),'processed'=>$processed,'tick_s'=>round(microtime(true)-$started,2),
            'steps'=>array_map(static fn($t)=>['n'=>$t['n'],'s'=>round($t['s'],2)],$this->timing)];
        @file_put_contents($file,json_encode(array_slice($log,-60),JSON_UNESCAPED_UNICODE));
        $this->timing=[];
    }
    /**
     * 05.12.2026: Tam tur ~20 dk sürüyordu (43.551 kayıt, iki tam Trendyol katalog okuması, XML indirmesi,
     * 2 saatte ~10 bin görsel indirmesi) ve ardından yalnız 15 dk dinleniyordu: günde ~35 tur. Aynı 2 saatte
     * tek bir stok isteği gönderdi. Stok kapatma zaten stok senkronunun işi; denetim artık tamamlanan turdan
     * sonra REST saniye bekler (CATALOG_AUDIT_REST_MINUTES ile değiştirilir, 15 eski davranış). Panelden
     * istenen denetim (request) beklemez. Başarısız tur eskisi gibi 5 dk sonra yeniden dener.
     */
    public const REST=10800;
    public const RETRY_AFTER_FAILURE=300;
    public static function restSeconds(): int
    {
        $minutes=function_exists('env')?env('CATALOG_AUDIT_REST_MINUTES',null):null;
        if($minutes===null||$minutes===''||!is_numeric($minutes))return self::REST;
        return max(0,(int)$minutes)*60;
    }
    /** Pure (unit tested): biten/başarısız turdan sonra yeni tur başlamalı mı? */
    public static function nextPassDue(string $status,?int $elapsed,int $rest): bool
    {
        if($elapsed===null)return true;
        return $elapsed>=($status==='failed'?self::RETRY_AFTER_FAILURE:$rest);
    }
    /**
     * 06.12.2026: Hosting yarım çekirdekle sınırlı (CloudLinux CPU %50). 05.12'deki 23 CPU sınırı aşımının 21'i
     * denetim turlarının çalıştığı saatlerdeydi: bir tick 50 sn kesintisiz çalışıyor, süresinin %57'si
     * ~15 bin tedarikçi görselini indirip çözmekle geçiyordu. Denetim artık kendi işlem CPU süresini ölçer ve
     * CPU süresi duvar saatinin CPU_PERCENT yüzdesini aşınca bekler: indirme beklemesi CPU saymaz, yalnız
     * çözme/karşılaştırma yavaşlar. CATALOG_AUDIT_CPU_PERCENT ile değiştirilir; 0 eski (sınırsız) davranış.
     */
    public const CPU_PERCENT=25;
    public static function cpuPercent(): int
    {
        $value=function_exists('env')?env('CATALOG_AUDIT_CPU_PERCENT',null):null;
        if($value===null||$value===''||!is_numeric($value))return self::CPU_PERCENT;
        return max(0,min(100,(int)$value));
    }
    /** Pure (unit tested): CPU payını percent'e indirmek için kaç mikrosaniye beklenmeli. */
    public static function pauseMicros(float $cpuSeconds,float $wallSeconds,int $percent,float $maxSeconds): int
    {
        if($percent<=0||$percent>=100||$cpuSeconds<=0)return 0;
        $wait=$cpuSeconds*100/$percent-$wallSeconds;
        return $wait<=0?0:(int)round(min($wait,max(0.0,$maxSeconds))*1e6);
    }
    private static function cpuSeconds(): float
    {
        $u=getrusage();
        return ($u['ru_utime.tv_sec']??0)+($u['ru_utime.tv_usec']??0)/1e6+($u['ru_stime.tv_sec']??0)+($u['ru_stime.tv_usec']??0)/1e6;
    }
    private float $paceCpu=0.0;private float $paceWall=0.0;
    private function paceStart(): void { $this->paceCpu=self::cpuSeconds();$this->paceWall=microtime(true); }
    private function pace(float $deadline): void
    {
        $micros=self::pauseMicros(self::cpuSeconds()-$this->paceCpu,microtime(true)-$this->paceWall,self::cpuPercent(),$deadline-microtime(true));
        if($micros>0){$t=microtime(true);usleep($micros);$this->time('cpu_pause',$t);}
    }
    public function marketplace(): int
    {
        $mp=$this->get(Marketplace::class)->findBySlug('trendyol');
        if(!$mp||empty($mp['is_active'])||!$this->get(EntitlementService::class)->canAccessMarketplace((int)$mp['id'])||!$this->get(EntitlementService::class)->canAccessModule('products'))throw new \RuntimeException('Aktif ve yetkili Trendyol bağlantısı gerekli.');
        return (int)$mp['id'];
    }
    public function configure(bool $enabled,bool $publish,?bool $enrich=null): void
    {
        $this->marketplace();
        if($enrich!==null)$this->settings->setValue('catalog_source_enrichment',$enrich?'1':'0');
        $this->settings->setMany(['catalog_audit_enabled'=>$enabled?'1':'0','catalog_auto_publish'=>$publish?'1':'0']);
    }
    public function configuration(): array
    {
        return ['enabled'=>$this->settings->getValue('catalog_audit_enabled','0')==='1',
            'publish'=>$this->settings->getValue('catalog_auto_publish','0')==='1',
            'enrich'=>$this->settings->getValue('catalog_source_enrichment','0')==='1',
            'heartbeat'=>$this->settings->getValue('catalog_audit_heartbeat')];
    }
    public function request(): array
    {
        $mid=$this->marketplace();$lock='catalog_audit_'.$this->repo->store();
        if(!(int)($this->repo->db->fetchOne('SELECT GET_LOCK(?,0) ok',[$lock])['ok']??0))return $this->repo->latest($mid)??[];
        try {
            $last=$this->repo->latest($mid);
            if($last&&in_array($last['status'],['preparing','running'],true))return $last;
            return $this->repo->create($mid);
        }finally{$this->repo->db->query('SELECT RELEASE_LOCK(?)',[$lock]);}
    }
    public function tick(int $seconds=45): array
    {
        if(!$this->configuration()['enabled'])return ['paused'=>true];
        $mid=$this->marketplace();$lock='catalog_audit_'.$this->repo->store();
        if(!(int)($this->repo->db->fetchOne('SELECT GET_LOCK(?,0) ok',[$lock])['ok']??0))return ['busy'=>true];
        $run=null;$deadline=microtime(true)+max(10,$seconds);
        $this->paceStart();
        try {
            $this->settings->setValue('catalog_audit_heartbeat',date('Y-m-d H:i:s'));
            $this->reconcileReceipts($mid,$deadline);
            $run=$this->repo->latest($mid);
            if(!$run||in_array($run['status'],['complete','failed'],true)){
                // Süre veritabanının kendi saatiyle ölçülür (updated_at NOW() ile yazılıyor).
                $elapsed=$run?$this->repo->db->fetchOne('SELECT TIMESTAMPDIFF(SECOND,updated_at,NOW()) e FROM catalog_audit_runs WHERE store_id=? AND id=?',[$this->repo->store(),$run['id']])['e']??null:null;
                if($run&&!self::nextPassDue((string)$run['status'],$elapsed===null?null:(int)$elapsed,self::restSeconds()))return ['waiting'=>true];
                $run=$this->repo->create($mid);
            }
            if($run['status']==='preparing'){
                $snapshot=$this->prepare($mid);$this->repo->saveSnapshot((int)$run['id'],$snapshot);
                $run['total']=count($snapshot['entities']);$this->repo->progress((int)$run['id'],'running',0,$run['total']);
            }else $snapshot=$this->repo->snapshot((int)$run['id']);
            // Refresh source data during long passes; a failed refresh never turns missing rows into zero stock.
            // Refreshed at 10 minutes so a tick never runs into dispatch()'s 15-minute freshness guard: with the
            // same threshold, a tick starting just before the mark sent nothing until the next full pass.
            if(($snapshot['source_at']??0)<time()-600){
                $snapshot['sources']=$this->sources();$snapshot['source_at']=time();$this->repo->saveSnapshot((int)$run['id'],$snapshot);
            }
            if($this->configuration()['publish'])$this->retryUnsubmitted($mid,(int)$run['id'],$snapshot,$deadline);
            $cursor=(int)$run['cursor_pos'];$processed=0;$tickStarted=microtime(true);
            while($cursor<count($snapshot['entities'])&&microtime(true)<$deadline){
                if(!$this->configuration()['enabled'])break;
                $this->pace($deadline);if(microtime(true)>=$deadline)break;
                if($processed%10===0){
                    $urls=[];
                    foreach(array_slice($snapshot['entities'],$cursor,10)as$next){
                        $source=$snapshot['sources'][(int)$next['profile_id']]['rows'][(string)$next['sku']]??null;
                        array_push($urls,...array_map([CatalogAuditPolicy::class,'url'],$source['images']??[]),...($next['remote']['images']??[]));
                    }
                    $t=microtime(true);$fetched=$this->images->prefetch($urls);$this->time('prefetch_images',$t);
                    $this->pace($deadline);
                    $this->timing['prefetch_downloads']['n']=($this->timing['prefetch_downloads']['n']??0)+$fetched;$this->timing['prefetch_downloads']['s']=($this->timing['prefetch_downloads']['s']??0)+count($urls);
                }
                $entity=$snapshot['entities'][$cursor];
                try {
                    $t=microtime(true);
                    $proof=$this->configuration()['enrich']?$this->get(CatalogEvidenceEnricher::class)->complete($mid,$entity,$snapshot):null;
                    $this->time('enrich',$t);$t=microtime(true);
                    $item=$this->inspect($mid,$entity,$snapshot);
                    $this->time('inspect',$t);
                    if($proof&&!empty($proof['category'])&&(string)$proof['category']['id']===(string)($item['checks']['category_id']??'')){
                        $remaining=array_values(array_diff($item['checks']['errors'],['Kategori, özellik ve görsel içerik onayı gerekli.']));
                        // Matching supplier facts plus all technical/image checks are evidence; API acceptance alone is not.
                        if(!$remaining&&empty($item['checks']['reviewed'])&&!empty($item['fingerprint'])){
                            $proof['images']='XML/panel image identity and fetched image checks passed';
                            if($reviewed=$this->get(Product::class)->find((int)$item['product_id']))$proof['content_hash']=$this->contentHash($reviewed);
                            $this->repo->review($mid,(int)$item['product_id'],$item['fingerprint'],$proof,null);
                            $item=$this->inspect($mid,$entity,$snapshot);
                        }
                        $item['checks']['source_evidence']=$proof;
                    }
                    $t=microtime(true);
                    if($this->configuration()['publish'])$item=$this->dispatch($mid,(int)$run['id'],$item,$snapshot,true);
                    $this->time('dispatch:'.$item['status'],$t);
                    if($item['status']==='queued'){
                        // Stored with its send result when the queue is flushed; nothing was recorded yet.
                        $this->publishQueue[]=$item;
                        if(count($this->publishQueue)>=self::PUBLISH_BATCH)$this->flushPublishQueue($mid,(int)$run['id']);
                        $cursor++;$processed++;
                        $this->repo->progress((int)$run['id'],'running',$cursor,(int)$run['total']);
                        continue;
                    }
                }catch(\Throwable $e){
                    $item=['key'=>$entity['key'],'product_id'=>$entity['product_id']??null,'source_product_id'=>$entity['source_product_id']??null,
                        'sku'=>$entity['sku']??'','barcode'=>$entity['remote']['barcode']??'','name'=>$entity['remote']['name']??'',
                        'status'=>'check_failed','checks'=>['errors'=>[$e->getMessage()]],'remote'=>$entity['remote']??null];
                }
                $this->repo->put($mid,(int)$run['id'],$item);$cursor++;$processed++;
                $this->repo->progress((int)$run['id'],'running',$cursor,(int)$run['total']);
            }
            if($cursor===count($snapshot['entities'])){
                // Retain disappeared identities in the same report; do not silently discard old problems.
                $this->repo->db->query("UPDATE catalog_audit_items SET status='not_observed' WHERE store_id=? AND marketplace_id=? AND run_id<>?",[$this->repo->store(),$mid,$run['id']]);
                $this->repo->progress((int)$run['id'],'complete',$cursor,(int)$run['total']);
                $this->repo->db->query('DELETE FROM catalog_image_checks WHERE store_id=? AND checked_at < DATE_SUB(NOW(),INTERVAL 7 DAY)',[$this->repo->store()]);
                $keep=$this->repo->db->fetchAll('SELECT id FROM catalog_audit_runs WHERE store_id=? AND marketplace_id=? ORDER BY id DESC LIMIT 2',[$this->repo->store(),$mid]);
                $keepIds=array_column($keep,'id');
                foreach(glob($this->repo->directory().'/run-*.json')?:[]as$file)if(preg_match('/run-([0-9]+)\.json$/',$file,$match)&&!in_array($match[1],$keepIds))unlink($file);
            }
            $this->flushPublishQueue($mid,(int)$run['id']);
            $this->saveTiming($processed,$tickStarted);
            return ['run_id'=>$run['id'],'checked'=>$cursor,'total'=>$run['total'],'processed'=>$processed];
        }catch(\Throwable $e){
            // Items already checked must not lose their send because a later one failed the tick.
            if($run)try{$this->flushPublishQueue($mid,(int)$run['id']);}catch(\Throwable){}
            if($run)$this->repo->progress((int)$run['id'],'failed',(int)$run['cursor_pos'],(int)$run['total'],$e->getMessage());
            throw $e;
        }finally{$this->repo->db->query('SELECT RELEASE_LOCK(?)',[$lock]);}
    }
    private function sources(): array
    {
        $sources=[];
        $profiles=$this->repo->db->fetchAll("SELECT id FROM xml_profiles WHERE store_id=? AND is_active=1 AND direction='import'",[$this->repo->store()]);
        foreach($profiles as$p){
            try {
                $s=$this->get(XmlProfileImportService::class)->snapshotForAudit((int)$p['id']);
                // Credentials/source URLs are deliberately excluded from audit files and reports.
                foreach($s['rows']as&$row)$row=array_intersect_key($row,array_flip(['sku','name','description','stock_qty','cost_price','base_price','images']));unset($row);
                $sources[$p['id']]=['checked_at'=>$s['checked_at'],'sha256'=>$s['sha256'],'rows'=>$s['rows']];
            }catch(\Throwable){
                // An unavailable supplier blocks only its own products, and never means an empty feed.
                $sources[$p['id']]=['checked_at'=>date(DATE_ATOM),'error'=>'XML profili #'.$p['id'].' tam okunamadı; bağlantı ve alan eşleştirmesi kontrol edilmeli.'];
            }
        }
        return $sources;
    }
    private function prepare(int $mid): array
    {
        $sources=$this->sources();$api=$this->get(TrendyolService::class);
        $remote=CatalogAuditPolicy::remoteRows($api->readProductCatalog(true),$api->readProductCatalog(false));
        $db=$this->repo->db;$sid=$this->repo->store();
        $products=$db->fetchAll('SELECT id,sku,barcode,xml_profile_id FROM products WHERE store_id=? ORDER BY id',[$sid]);
        $byId=array_column($products,null,'id');$barcodes=[];$skus=[];$profileSku=[];
        foreach($products as$p){if($p['barcode']!=='')$barcodes[(string)$p['barcode']][]=(int)$p['id'];$skus[(string)$p['sku']][]=(int)$p['id'];if($p['xml_profile_id'])$profileSku[$p['xml_profile_id']][(string)$p['sku']][]=(int)$p['id'];}
        // İlanın Trendyol'daki stok kodu: tedarikçi kodu değiştirince ürünün kodu yenilenir, ilanınki eski kalır.
        $listingSku=[];
        foreach($db->fetchAll('SELECT product_id,marketplace_barcode,marketplace_sku FROM marketplace_products WHERE store_id=? AND marketplace_id=?',[$sid,$mid])as$l){if((string)$l['marketplace_barcode']!=='')$barcodes[(string)$l['marketplace_barcode']][]=(int)$l['product_id'];$listingSku[(int)$l['product_id']]=(string)$l['marketplace_sku'];}
        $links=array_column($this->get(XmlStockLinks::class)->rows($mid),null,'barcode');$entities=[];$used=[];$seen=[];$barcodeCounts=array_count_values(array_column($remote,'barcode'));
        foreach($remote as$r){
            $barcode=$r['barcode'];$link=$links[$barcode]??null;$ids=array_values(array_unique($barcodes[$barcode]??[]));
            if(!$ids)$ids=array_values(array_unique($skus[$r['sku']]??[]));
            $pid=$link['legacy_product_id']??(count($ids)===1?$ids[0]:null);$source=$link?($link['source_product_id']??null):$pid;
            $p=$source?($byId[$source]??null):null;
            $error=($barcodeCounts[$barcode]??0)>1?'Aynı barkod birden çok Trendyol durumunda; kimlik yeniden kontrol edilmeli.':null;
            $seen[$barcode]=true;
            if(!$pid&&!$link)$error='Trendyol ilanının panel bağlantısı eksik veya belirsiz.';
            elseif(!$link&&!self::sameListing((string)$r['sku'],(string)($byId[$pid]['sku']??''),$listingSku[$pid]??''))$error='Barkod eşleşiyor ancak stok kodu farklı; kimlik onayı gerekli.';
            $entities[]=['key'=>'barcode:'.hash('sha256',$barcode).($error&&isset($used['remote:'.$barcode])?':duplicate':''),'product_id'=>$pid,'source_product_id'=>$source,
                'profile_id'=>$link['xml_profile_id']??($p['xml_profile_id']??null),'sku'=>$link['source_sku']??($p['sku']??$r['sku']),
                'remote'=>$r,'identity_error'=>$error,'linked'=>(bool)$link];
            $used['remote:'.$barcode]=true;if($pid)$used[$pid]=true;if($source)$used[$source]=true;
        }
        foreach($products as$p)if(!isset($used[$p['id']]))$entities[]=['key'=>$p['barcode']!==''&&count(array_unique($barcodes[(string)$p['barcode']]??[]))===1?'barcode:'.hash('sha256',(string)$p['barcode']):'product:'.$p['id'],'product_id'=>(int)$p['id'],'source_product_id'=>(int)$p['id'],
            'profile_id'=>$p['xml_profile_id'],'sku'=>$p['sku'],'remote'=>null,'identity_error'=>(count(array_unique($barcodes[(string)$p['barcode']]??[]))>1||count(array_unique($skus[(string)$p['sku']]??[]))>1)?'Aynı stok kodu veya barkod birden çok panel kaydına bağlı; mükerrer gönderim engellendi.':null,'linked'=>false];
        foreach($sources as$profile=>$s)foreach($s['rows']??[]as$sku=>$row)if(empty($profileSku[$profile][(string)$sku]))$entities[]=['key'=>'xml:'.$profile.':'.hash('sha256',(string)$sku),
            'product_id'=>null,'source_product_id'=>null,'profile_id'=>$profile,'sku'=>(string)$sku,'remote'=>null,'identity_error'=>'XML ürünü henüz panele alınmamış.','linked'=>false];
        return ['source_at'=>time(),'remote_at'=>date(DATE_ATOM),'sources'=>$sources,'entities'=>$entities];
    }
    /**
     * Pure (unit tested): barkodu eşleşen Trendyol ilanı bu ürünün ilanı mı? Stok kodu ürününkiyle ya da
     * panelin o ilan için kaydettiği Trendyol stok koduyla aynıysa evet.
     */
    public static function sameListing(string $remoteSku,string $productSku,string $listingSku): bool
    {
        return $remoteSku===$productSku||($listingSku!==''&&$remoteSku===$listingSku);
    }
    private function linkedPricesEnabled(int $mid): bool
    {
        $config=json_decode($this->get(\App\Models\Marketplace::class)->find($mid)['extra_config_json']??'{}',true)?:[];
        return !empty($config['xml_linked_prices']);
    }
    private function inspect(int $mid,array $entity,array $snapshot): array
    {
        $product=$entity['product_id']?$this->get(Product::class)->find((int)$entity['product_id']):null;
        $sourceProduct=$entity['source_product_id']?$this->get(Product::class)->find((int)$entity['source_product_id']):null;
        $profile=(int)$entity['profile_id'];$remote=$entity['remote'];$errors=[];
        if($entity['identity_error'])$errors[]=$entity['identity_error'];
        $sourceKnown=isset($snapshot['sources'][$profile]['rows'])&&empty($snapshot['sources'][$profile]['error']);$source=$snapshot['sources'][$profile]['rows'][(string)$entity['sku']]??null;
        $item=['key'=>$entity['key'],'product_id'=>$entity['product_id'],'source_product_id'=>$entity['source_product_id'],'sku'=>$entity['sku'],
            'barcode'=>$remote['barcode']??($product['barcode']??''),'name'=>$product['name']??$remote['name']??$source['name']??$entity['sku'],'remote'=>$remote,
            'checks'=>['errors'=>[],'differences'=>[],'xml_at'=>$snapshot['sources'][$profile]['checked_at']??null,'remote_at'=>$snapshot['remote_at']],
            'source_profile_id'=>$profile,'expected'=>null,'status'=>'needs_review'];
        if(!$sourceKnown)$errors[]=$snapshot['sources'][$profile]['error']??'Açık ve doğrulanmış bir XML kaynağı bulunamadı.';
        $unavailable=$sourceKnown&&(!$source||(int)$source['stock_qty']<=0);
        if($unavailable&&!$entity['identity_error']){
            $item['expected']=['barcode'=>$item['barcode'],'quantity'=>0];
            $item['checks']['errors']=$errors;$item['checks']['stock_reason']=$source?'XML stoğu sıfır.':'Ürün tam XML kaynağında bulunmuyor.';
            $item['status']=CatalogAuditPolicy::outcome($item['checks'],$remote,false);return $item;
        }
        if(!$product||!$sourceProduct){$item['checks']['errors']=array_values(array_unique(array_merge($errors,['Panel ürün bağlantısı bulunamadı.'])));return $item;}
        $supplierErrors=$this->get(SupplierCatalog::class)->errors($product);$errors=array_merge($errors,$supplierErrors);
        $mapping=$this->get(CategoryMarketplaceMapping::class)->forProduct($product,$mid)?:null;
        $item['fingerprint']=$this->contentFingerprint($product,$mapping);
        $item['checks']['images']=CatalogAuditPolicy::images($product);
        $item['checks']['category_id']=$mapping['marketplace_category_id']??null;
        $item['checks']['category_name']=$mapping['marketplace_category_name']??'';
        $item['checks']['reviewed']=!$supplierErrors&&$this->repo->reviewed($mid,(int)$product['id'],$item['fingerprint']);
        if($blocked=$this->repo->blockedReason($mid,$product))$errors[]='İçerik çelişkisi: '.$blocked;
        if($sourceKnown)$errors=array_merge($errors,CatalogAuditPolicy::sourceErrors($sourceProduct,$source));
        if(empty($product['is_active'])||!empty($product['is_archived'])||!empty($product['missing_stock']))$errors[]='Ürün panelde kapalı, arşivde veya XML stoğu kapalı.';
        if(!$mapping)$errors[]='Trendyol kategori eşleştirmesi eksik.';
        if(!$item['checks']['reviewed'])$errors[]='Kategori, özellik ve görsel içerik onayı gerekli.';
        $images=$item['checks']['images'];
        if(!$images)$errors[]='Ürün görseli yok.';
        $oldestImageAt=time();
        foreach($images as$url){
            $probe=$this->images->inspect($url);$oldestImageAt=min($oldestImageAt,(int)$probe['at']);
            $item['checks']['image_checks'][]=['url'=>$url,'ok'=>!empty($probe['ok']),'checked_at'=>date(DATE_ATOM,(int)$probe['at'])];
            if(empty($probe['ok']))$errors[]='Görsel erişim hatası ('.basename((string)parse_url($url,PHP_URL_PATH)).'): '.($probe['error']??'Okunamadı');
        }
        $item['checks']['images_checked_at']=date(DATE_ATOM,$oldestImageAt);
        $xmlPrice=$entity['linked']&&$this->linkedPricesEnabled($mid);
        $price=$this->get(PriceRuleEngine::class)->calculatePrice($xmlPrice?$sourceProduct:$product,$mid);
        $listing=$this->repo->db->fetchOne('SELECT * FROM marketplace_products WHERE store_id=? AND marketplace_id=? AND product_id=?',[$this->repo->store(),$mid,$product['id']])?:[];
        if(isset($listing['is_active'])&&!(int)$listing['is_active'])$errors[]='Pazaryeri ilanı panelde kapalı.';
        $quantity=TrendyolProductRules::quantity(max(0,StockAvailability::quantity($sourceProduct)-max(0,(int)($listing['stock_offset']??0))));
        $item['expected']=['barcode'=>$item['barcode'],'quantity'=>$quantity,'salePrice'=>(float)$price['sale_price'],'listPrice'=>(float)$price['list_price']];
        if((float)$price['sale_price']<=0)$errors[]='Hesaplanan fiyat sıfır veya geçersiz.';
        if($entity['linked']&&!$xmlPrice&&$sourceProduct['id']!==$product['id']){
            // A stock alias is not permission to replace the legacy price owner or content.
            if(abs((float)$product['cost_price']-(float)$sourceProduct['cost_price'])>.011||abs((float)$product['base_price']-(float)$sourceProduct['base_price'])>.011)$errors[]='Eski ilanın fiyat tabanı XML ile farklı; fiyat kaynağı incelemesi gerekli.';
        }
        $rejected=$remote&&str_contains(strtolower($remote['status']),'reject');
        if(!$remote||$rejected){
            if(!CatalogAuditPolicy::validPublishBarcode($item['barcode']))$errors[]='Trendyol barkodu en fazla 40 karakter olmalı; harf, rakam, nokta, tire ve alt çizgi kullanılabilir. Barkod kimliği düzeltilmeden otomatik gönderilmez.';
            $preview=$this->get(ProductPublishService::class)->previewForPublish((int)$product['id'],$mid);
            $errors=array_merge($errors,$preview['errors']);
            if(!empty($preview['item'])){$item['payload']=$preview['item'];$item['expected']=array_intersect_key($preview['item'],array_flip(['barcode','quantity','salePrice','listPrice','categoryId']));}
        }else{
            if($remote['blocked'])$errors[]='Trendyol ilanı kilitli/arşivli veya kısıtlı.';
            if($remote['status']==='approved'&&$remote['quantity']>0&&!$remote['onSale'])$errors[]='Trendyol onaylı ancak satışta değil; ilan durumu incelenmeli.';
            if((string)($mapping['marketplace_category_id']??'')!==$remote['categoryId'])$errors[]='Trendyol kategorisi panel eşleştirmesinden farklı.';
            if(!$this->images->compare($images,$remote['images']))$errors[]='Trendyol görsellerinin XML/panel görselleriyle eşliği doğrulanamadı.';
            if(!CatalogAuditPolicy::sameInventory($item['expected'],$remote))$item['checks']['differences'][]='Trendyol stok/fiyatı hesaplanan değerlerden farklı.';
        }
        $item['checks']['errors']=array_values(array_unique($errors));
        $item['status']=CatalogAuditPolicy::outcome($item['checks'],$remote,true);
        if($rejected&&!$errors&&!empty($item['payload'])){
            $last=$this->repo->db->fetchOne("SELECT payload_hash FROM catalog_audit_actions WHERE store_id=? AND marketplace_id=? AND entity_key=? AND operation='publish' ORDER BY id DESC LIMIT 1",[$this->repo->store(),$mid,$item['key']]);
            $old=$this->repo->db->fetchOne('SELECT reviewed_fingerprint,checked_at FROM catalog_audit_items WHERE store_id=? AND marketplace_id=? AND entity_key=?',[$this->repo->store(),$mid,$item['key']]);
            $review=$this->repo->db->fetchOne('SELECT reviewed_at FROM catalog_content_reviews WHERE store_id=? AND marketplace_id=? AND product_id=?',[$this->repo->store(),$mid,$item['product_id']]);
            $changed=$last?($last['payload_hash']!==hash('sha256',CatalogAuditRepository::json($item['payload']))):($old&&($old['reviewed_fingerprint']!==$item['fingerprint']||strtotime($review['reviewed_at']??'')>strtotime($old['checked_at'])));
            if($changed){$item['status']='ready';$item['replace_rejected']=true;}
        }

        // A rejected request may never enter the remote catalogue. Keep the rejection visible
        // and do not automatically resend identical content simply because the barcode is absent.
        if(!$remote&&!empty($item['payload'])){
            $last=$this->repo->db->fetchOne("SELECT status,payload_hash,result_json FROM catalog_audit_actions WHERE store_id=? AND marketplace_id=? AND entity_key=? AND operation='publish' ORDER BY id DESC LIMIT 1",[$this->repo->store(),$mid,$item['key']]);
            if($last&&in_array($last['status'],['rejected','not_submitted'],true)&&hash('sha256',CatalogAuditRepository::json($item['payload']))===$last['payload_hash']){
                $result=json_decode($last['result_json'],true)?:[];
                $item['status']=$last['status']==='not_submitted'?'needs_review':'rejected';$item['checks']['errors'][]='Gönderim engeli: '.($result['rejection']??'Aynı içerik yeniden gönderilmedi.');
            }
        }
        return $item;
    }
    private function reconcileReceipts(int $mid,float $deadline): void
    {
        $db=$this->repo->db;$sid=$this->repo->store();
        $actions=$db->fetchAll("SELECT * FROM catalog_audit_actions WHERE store_id=? AND marketplace_id=? AND operation='publish' AND status IN ('accepted','unknown','submitting') ORDER BY updated_at,id LIMIT 20",[$sid,$mid]);
        foreach($actions as$action){
            if(microtime(true)>$deadline-5)break;
            $result=json_decode($action['result_json']??'null',true)?:[];$payload=json_decode($action['payload_json'],true);
            if(($result['receipt_checked_at']??0)>time()-300||empty($result['batch_ids']))continue;
            // Receipts expire after four hours. Absence or a failed read never proves rejection.
            if(strtotime($action['created_at'])<time()-4*3600)continue;
            $reason=null;$result['receipt_checked_at']=time();
            foreach($result['batch_ids']as$batch){
                try{
                    $receipt=$this->get(TrendyolService::class)->getBatchStatus((string)$batch);$matches=[];
                    foreach($receipt['items']??[]as$entry){
                        $request=$entry['requestItem']['product']??$entry['requestItem']??[];
                        $barcode=(string)($request['barcode']??'');$sku=(string)($request['stockCode']??'');
                        // The API can strip spaces from invalid barcodes in its own receipt.
                        // An exact, unique SKU in this action's batch still identifies its rejection.
                        if(($barcode===(string)$payload['barcode']&&($sku===''||$sku===(string)$payload['stockCode']))
                            ||($sku!==''&&$sku===(string)$payload['stockCode']))$matches[]=$entry;
                    }
                    if(count($matches)===1&&strtoupper((string)($matches[0]['status']??''))==='FAILED'){
                        $reasons=$matches[0]['failureReasons']??[];
                        $reason=is_array($reasons)?implode('; ',array_map(static fn($r)=>is_array($r)?(string)($r['message']??json_encode($r,JSON_UNESCAPED_UNICODE)):(string)$r,$reasons)):(string)$reasons;
                        $reason=$reason?:'Pazaryeri ürün isteğini reddetti.';break;
                    }
                }catch(\Throwable $e){$result['receipt_error']=$e->getMessage();}
            }
            if($reason!==null){
                $result['rejection']=$reason;$this->repo->actionResult((int)$action['id'],'rejected',$result);
                $row=$db->fetchOne('SELECT checks_json FROM catalog_audit_items WHERE store_id=? AND marketplace_id=? AND entity_key=?',[$sid,$mid,$action['entity_key']]);
                if($row){$checks=json_decode($row['checks_json'],true)?:[];$checks['errors']=array_values(array_unique(array_merge($checks['errors']??[],['Trendyol reddetti: '.$reason])));
                    $db->query("UPDATE catalog_audit_items SET status='rejected',checks_json=? WHERE store_id=? AND marketplace_id=? AND entity_key=? AND status='awaiting_result'",[CatalogAuditRepository::json($checks),$sid,$mid,$action['entity_key']]);}
            }else $this->repo->actionResult((int)$action['id'],$action['status'],$result);
        }
    }
    private function retryUnsubmitted(int $mid,int $run,array $snapshot,float $deadline): void
    {
        // Retry only a proven pre-request lock failure. Unknown HTTP outcomes stay pending.
        $rows=$this->repo->db->fetchAll("SELECT a.* FROM catalog_audit_actions a WHERE a.store_id=? AND a.marketplace_id=? AND a.operation='publish' AND a.status='retryable' AND a.updated_at<DATE_SUB(NOW(),INTERVAL 60 SECOND) AND NOT EXISTS(SELECT 1 FROM catalog_audit_actions newer WHERE newer.store_id=a.store_id AND newer.marketplace_id=a.marketplace_id AND newer.entity_key=a.entity_key AND newer.id>a.id) ORDER BY a.id LIMIT 10",[$this->repo->store(),$mid]);
        if(!$rows)return;
        $entities=array_column($snapshot['entities'],null,'key');
        foreach($rows as$row){
            if(microtime(true)>$deadline-10||!$this->configuration()['enabled']||!$this->configuration()['publish'])break;
            $entity=$entities[$row['entity_key']]??null;if(!$entity)continue;
            try{
                $item=$this->inspect($mid,$entity,$snapshot);
                if($item['status']==='ready')$item=$this->dispatch($mid,$run,$item,$snapshot);
            }catch(\Throwable $e){$this->repo->actionResult((int)$row['id'],'retryable',['error'=>$e->getMessage()]);continue;}
            $this->repo->actionResult((int)$row['id'],'superseded',['reason'=>'Fresh source, identity and publish checks repeated before retry']);
            $this->repo->put($mid,$run,$item);
        }
    }
    /**
     * Sends the queued new listings in ONE create request instead of one request each (0.8 s per
     * product on live). Every item passed dispatch()'s checks moments ago; intents are written only
     * now, so a tick that dies before the flush leaves nothing pending and the next pass retries.
     * The outcome is read per product: the publish service records each product's own state.
     */
    private function flushPublishQueue(int $mid,int $run): void
    {
        if(!$this->publishQueue)return;
        $queue=$this->publishQueue;$this->publishQueue=[];
        $ids=[];
        foreach($queue as$i=>$item)$ids[$i]=$this->repo->intent($mid,$run,$item,'publish',$item['payload']);
        $t=microtime(true);
        try{
            $result=$this->get(ProductPublishService::class)->publishProducts(array_map(static fn($q)=>(int)$q['product_id'],$queue),$mid);
        }catch(\App\Services\PublishBusyException $e){
            foreach($queue as$i=>$item){
                $this->repo->actionResult($ids[$i],'retryable',['error'=>$e->getMessage()]);
                $item['status']='ready';$item['checks']['errors'][]='Gönderim sırası dolu; sonraki otomatik kontrolde yeniden denenecek.';
                $this->repo->put($mid,$run,$item);
            }
            return;
        }catch(\Throwable $e){
            foreach($queue as$i=>$item){
                $this->repo->actionResult($ids[$i],'unknown',['error'=>$e->getMessage()]);
                $item['status']='awaiting_result';$item['checks']['errors'][]='İstek sonucu belirsiz: '.$e->getMessage();
                $this->repo->put($mid,$run,$item);
            }
            return;
        }finally{$this->time('send:publish_batch',$t);}
        $listings=[];
        foreach($queue as$item)$listings[(int)$item['product_id']]=$this->repo->db->fetchOne('SELECT is_listed,sync_error FROM marketplace_products WHERE store_id=? AND marketplace_id=? AND product_id=?',[$this->repo->store(),$mid,(int)$item['product_id']])?:[];
        foreach($queue as$i=>$item){
            $own=self::productResult($result,(int)$item['product_id'],$listings[(int)$item['product_id']]);
            $state=CatalogAuditPolicy::submissionState($own);
            if(in_array($state,['rejected','not_submitted'],true))$own['rejection']=self::responseErrors($own['errors'])?:'Gönderim doğrulaması başarısız.';
            $this->repo->actionResult($ids[$i],$state,$own);
            $item['status']=$state==='rejected'?'rejected':($state==='not_submitted'?($item['remote']?'rejected':'needs_review'):'awaiting_result');
            if(!empty($own['errors']))$item['checks']['errors'][]='Gönderim yanıtı: '.self::responseErrors($own['errors']);
            $this->repo->put($mid,$run,$item);
        }
    }

    /**
     * Pure (unit tested): one product's share of a multi-product publish result, in the shape a
     * single-product publish returns, so submissionState() judges it exactly as before.
     */
    public static function productResult(array $result,int $productId,array $listing): array
    {
        $errors=array_values(array_filter($result['errors']??[],static fn($e)=>(int)($e['product_id']??-1)===$productId));
        $pending=str_starts_with((string)($listing['sync_error']??''),'Batch kontrol bekliyor: ');
        if($errors){
            // Messages the publish service writes when it never sent the product.
            $notSent=['Validasyon hatası','Önceki gönderim','Bu XML ürünü','Mevcut Trendyol kaydı'];
            foreach($notSent as$prefix)if(str_starts_with((string)$errors[0]['error'],$prefix))return ['skipped'=>1,'errors'=>$errors];
            if($pending)return ['processing'=>1,'errors'=>$errors,'batch_ids'=>[trim(substr((string)$listing['sync_error'],strlen('Batch kontrol bekliyor: ')))]];
            return ['failed'=>1,'errors'=>$errors];
        }
        if($pending)return ['processing'=>1,'errors'=>[],'batch_ids'=>[trim(substr((string)$listing['sync_error'],strlen('Batch kontrol bekliyor: ')))]];
        if(!empty($result['batch_ids'])&&!empty($listing['is_listed']))return ['success'=>1,'errors'=>[],'batch_ids'=>$result['batch_ids']];
        return ['errors'=>[]];
    }

    private function dispatch(int $mid,int $run,array $item,array $snapshot,bool $defer=false): array
    {
        $pending=$this->repo->pending($mid,$item['key']);
        if($pending){
            $payload=json_decode($pending['payload_json'],true);
            $confirmed=$item['remote']&&($pending['operation']==='publish'||CatalogAuditPolicy::sameInventory($payload,$item['remote']));
            if($confirmed)$this->repo->actionResult((int)$pending['id'],str_contains(strtolower($item['remote']['status']),'reject')?'rejected':'confirmed',['observed_at'=>$snapshot['remote_at']]);
            elseif($pending['operation']!=='publish'&&(strtotime($pending['created_at'])<time()-300||($item['status']==='close_required'&&(int)($payload['quantity']??0)>0))){
                // Inventory writes are idempotent; a fresh safe zero must supersede an old positive request.
                $this->repo->actionResult((int)$pending['id'],'superseded',['reason'=>'Fresh inventory will be revalidated before retry']);
            }
            else{$item['status']='awaiting_result';$item['checks']['errors'][]='Önceki isteğin sonucu henüz doğrulanamadı; mükerrer istek gönderilmedi.';return $item;}
        }
        if(!in_array($item['status'],['ready','sync_required','close_required'],true))return $item;
        if(($snapshot['source_at']??0)<time()-900){$item['status']='needs_review';$item['checks']['errors'][]='Güncel XML kontrolü bekleniyor.';return $item;}
        $payload=$item['expected'];$publish=$item['status']==='ready';
        if($item['status']==='close_required'){
            // Existing zero-stock protection remains the final authority; never bypass it.
            $guarded=$this->get(XmlStockLinks::class)->guardPayload([$payload],$mid)[0];
            $source=$this->get(Product::class)->find((int)$item['source_product_id']);
            if($guarded['quantity']!==0||($source&&StockAvailability::quantity($source)>0)){
                $item['checks']['errors'][]='XML stok kapatma senkronu henüz panele işlenmemiş; güvenli sıfırlama bekleniyor.';return $item;
            }
        }else{
            if($item['checks']['errors'])return $item;
            foreach($item['checks']['images']??[]as$url)if(empty($this->images->inspect($url,900)['ok']))throw new \RuntimeException('Gönderim öncesi görsel erişimi doğrulanamadı.');
            $current=$this->get(Product::class)->find((int)$item['product_id']);
            $mapping=$this->get(CategoryMarketplaceMapping::class)->forProduct($current,$mid)?:null;
            if($this->contentFingerprint($current,$mapping)!==$item['fingerprint'])throw new \RuntimeException('Ürün kontrol sırasında değişti; tekrar incelenecek.');
            $sourceNow=$this->get(Product::class)->find((int)$item['source_product_id']);
            $sourceRow=$snapshot['sources'][(int)($item['source_profile_id']??0)]['rows'][(string)$item['sku']]??null;
            if(!$sourceNow||CatalogAuditPolicy::sourceErrors($sourceNow,$sourceRow))throw new \RuntimeException('Gönderim öncesi XML/panel stok veya fiyatı değişti; tekrar incelenecek.');
            if(!$publish){
                $xmlPrice=$this->linkedPricesEnabled($mid)&&!empty($this->get(XmlStockLinks::class)->productForListing($mid,(string)$payload['barcode']));
                $priceNow=$this->get(PriceRuleEngine::class)->calculatePrice($xmlPrice?$sourceNow:$current,$mid);
                $listingNow=$this->repo->db->fetchOne('SELECT is_active,stock_offset FROM marketplace_products WHERE store_id=? AND marketplace_id=? AND product_id=?',[$this->repo->store(),$mid,$current['id']])?:[];
                $quantityNow=TrendyolProductRules::quantity(max(0,StockAvailability::quantity($sourceNow)-max(0,(int)($listingNow['stock_offset']??0))));
                if(empty($current['is_active'])||!empty($current['is_archived'])||(isset($listingNow['is_active'])&&!$listingNow['is_active'])||$quantityNow!==(int)$payload['quantity']||abs($priceNow['sale_price']-$payload['salePrice'])>.011||abs($priceNow['list_price']-$payload['listPrice'])>.011)throw new \RuntimeException('Stok/fiyat kuralı kontrol sırasında değişti; eski değer gönderilmedi.');
            }
            if($publish){
                $t=microtime(true);
                $preview=$this->get(ProductPublishService::class)->previewForPublish((int)$item['product_id'],$mid);
                $this->time('send:preview',$t);$t=microtime(true);
                if(empty($preview['valid'])||$preview['item']!==$item['payload'])throw new \RuntimeException('Gönderim önizlemesi değişti; tekrar incelenecek.');
                $existing=$this->get(TrendyolService::class)->findProductsByBarcode((string)$payload['barcode']);
                $this->time('send:barcode_lookup',$t);
                if(!CatalogAuditPolicy::barcodeAbsent($existing)&&!( !empty($item['replace_rejected'])&&CatalogAuditPolicy::canReplaceRejected($existing,(string)$payload['barcode'],(string)$current['sku']) )){$item['status']='awaiting_result';$item['checks']['errors'][]='Barkod Trendyol’da bulundu; sonraki tam katalog kontrolü bekleniyor.';return $item;}
            }
        }
        $operation=$publish?'publish':($item['status']==='close_required'?'close':'inventory');
        if($publish&&$defer){$item['status']='queued';return $item;}
        $id=$this->repo->intent($mid,$run,$item,$operation,$publish?$item['payload']:$payload);
        try {
            $t=microtime(true);
            $result=$publish?$this->get(ProductPublishService::class)->publishProducts([(int)$item['product_id']],$mid):$this->get(TrendyolService::class)->updateStock([$payload]);
            $this->time($publish?'send:publish_call':'send:stock_call',$t);
            // A transport response is only a submission. Remote observation confirms completion on the next pass.
            $state=$publish?CatalogAuditPolicy::submissionState($result):'accepted';
            if(in_array($state,['rejected','not_submitted'],true))$result['rejection']=self::responseErrors($result['errors']??[])?:'Gönderim doğrulaması başarısız.';
            $this->repo->actionResult($id,$state,$result);
            $item['status']=$state==='rejected'?'rejected':($state==='not_submitted'?($item['remote']?'rejected':'needs_review'):'awaiting_result');
            if(!empty($result['errors']))$item['checks']['errors'][]='Gönderim yanıtı: '.self::responseErrors($result['errors']);
        }catch(\App\Services\PublishBusyException $e){
            // No request was sent. Do not turn a local lock conflict into an indefinite pending publish.
            $this->repo->actionResult($id,'retryable',['error'=>$e->getMessage()]);$item['status']='ready';
            $item['checks']['errors'][]='Gönderim sırası dolu; sonraki otomatik kontrolde yeniden denenecek.';
        }catch(\Throwable $e){$this->repo->actionResult($id,'unknown',['error'=>$e->getMessage()]);$item['status']='awaiting_result';$item['checks']['errors'][]='İstek sonucu belirsiz: '.$e->getMessage();}
        return $item;
    }
    private static function responseErrors(array $errors): string
    {
        return implode('; ',array_map(static fn($e)=>is_array($e)?(string)($e['error']??'Pazaryeri hatası'):(string)$e,array_slice($errors,0,5)));
    }
    /** Product content without its category/attribute mapping: tells a mapping-only change from a content change. */
    public function contentHash(array $product): string
    {
        $product['_attribute_values']=$this->get(\App\Models\ProductAttributeValue::class)->getByProduct((int)$product['id']);
        return CatalogAuditPolicy::fingerprint($product,null);
    }
    public function contentFingerprint(array $product,?array $mapping): string
    {
        $product['_attribute_values']=$this->get(\App\Models\ProductAttributeValue::class)->getByProduct((int)$product['id']);
        return CatalogAuditPolicy::fingerprint($product,$mapping);
    }
    /**
     * Category-level content approval after the user has reviewed the category's attribute mapping.
     * Records the same per-product review as approve(), but only for products whose Trendyol attributes
     * now resolve completely. Products with a content conflict, a supplier difference or their own
     * category selection keep needing an individual review; an existing conflict is never overwritten.
     * @return array{reviewed:int,already:int,attribute_errors:int,individual:int,total:int,limited:bool}
     */
    /**
     * Category-wide content approval. Covers the category's own products and those whose per-product
     * override ("ürüne özel kategori seçimi") points to the SAME Trendyol category: source enrichment
     * opens such an override only to carry the product's attribute values, so the category the user
     * reviews is the one they are sent to. A product moved to a different Trendyol category is still
     * reviewed individually. Works through the category by product id; pass last_id as $after.
     */
    public function approveMapping(int $mappingId,int $user,bool $includeUnreviewed=false,int $limit=1000,int $after=0): array
    {
        $mid=$this->marketplace();
        $mapping=$this->get(CategoryMarketplaceMapping::class)->find($mappingId);
        if(!$mapping||(int)$mapping['marketplace_id']!==$mid)throw new \RuntimeException('Trendyol kategori eşleştirmesi bulunamadı.');
        $rows=$this->repo->db->fetchAll('SELECT p.id FROM products p WHERE p.store_id=? AND p.category_id=? AND p.id>? AND COALESCE(p.is_archived,0)=0 ORDER BY p.id LIMIT '.(max(1,$limit)+1),[$this->repo->store(),(int)$mapping['category_id'],max(0,$after)]);
        $limited=count($rows)>$limit;$rows=array_slice($rows,0,$limit);
        $out=['reviewed'=>0,'already'=>0,'attribute_errors'=>0,'individual'=>0,'unreviewed'=>0,'unreviewed_samples'=>[],'total'=>count($rows),'limited'=>$limited,
            'last_id'=>$rows?(int)$rows[count($rows)-1]['id']:max(0,$after)];
        foreach($rows as$row){
            $p=$this->get(Product::class)->find((int)$row['id']);if(!$p)continue;
            $m=$this->get(CategoryMarketplaceMapping::class)->forProduct($p,$mid)?:null;
            if(!$m||!self::coveredByMapping($m,$mapping)){$out['individual']++;continue;}
            $this->approveProduct($mid,$p,$m,$includeUnreviewed,$user,['type'=>'category_bulk_review','mapping_id'=>$mappingId,
                'note'=>'Kategori özellik eşleştirmesi kullanıcı tarafından toplu onaylandı.'],$out);
        }
        return $out;
    }
    /**
     * Products whose own Trendyol category (per-product override, mostly opened by source enrichment)
     * sits in a panel category that has no Trendyol mapping never reach approveMapping(). These are
     * grouped by their Trendyol target so the user can look at sample names per group before approving.
     * @return list<array{target:string,name:string,path:string,total:int,unreviewed:int,samples:list<string>}>
     */
    public function overrideGroups(): array
    {
        $mid=$this->marketplace();$sid=$this->repo->store();
        $groups=$this->repo->db->fetchAll('SELECT po.marketplace_category_id target,MAX(po.marketplace_category_name) name,MAX(po.marketplace_category_path) path,COUNT(*) total,
            SUM(CASE WHEN r.product_id IS NULL THEN 1 ELSE 0 END) unreviewed
            FROM product_marketplace_category_overrides po JOIN products p ON p.id=po.product_id AND p.store_id=po.store_id AND COALESCE(p.is_archived,0)=0
            LEFT JOIN catalog_content_reviews r ON r.store_id=po.store_id AND r.marketplace_id=po.marketplace_id AND r.product_id=po.product_id
            WHERE po.store_id=? AND po.marketplace_id=? GROUP BY po.marketplace_category_id ORDER BY total DESC',[$sid,$mid]);
        foreach($groups as&$g){
            $g['total']=(int)$g['total'];$g['unreviewed']=(int)$g['unreviewed'];$g['path']=(string)($g['path']??'');
            // Spread the samples over the group (not just the first ids) so a stray product type shows up.
            $g['samples']=array_column($this->repo->db->fetchAll('SELECT p.name FROM product_marketplace_category_overrides po JOIN products p ON p.id=po.product_id AND p.store_id=po.store_id
                WHERE po.store_id=? AND po.marketplace_id=? AND po.marketplace_category_id=? AND COALESCE(p.is_archived,0)=0 ORDER BY CRC32(p.id) LIMIT 12',[$sid,$mid,(string)$g['target']]),'name');
        }
        unset($g);
        return $groups;
    }
    /** Content approval for one override group (see overrideGroups); same rules as approveMapping(). */
    public function approveOverrides(string $target,int $user,int $limit=300,int $after=0): array
    {
        if($target===''||!ctype_digit($target))throw new \InvalidArgumentException('Geçersiz Trendyol kategori kimliği.');
        $mid=$this->marketplace();
        $rows=$this->repo->db->fetchAll('SELECT p.id FROM product_marketplace_category_overrides po JOIN products p ON p.id=po.product_id AND p.store_id=po.store_id
            WHERE po.store_id=? AND po.marketplace_id=? AND po.marketplace_category_id=? AND p.id>? AND COALESCE(p.is_archived,0)=0 ORDER BY p.id LIMIT '.(max(1,$limit)+1),
            [$this->repo->store(),$mid,$target,max(0,$after)]);
        $limited=count($rows)>$limit;$rows=array_slice($rows,0,$limit);
        $out=['reviewed'=>0,'already'=>0,'attribute_errors'=>0,'individual'=>0,'unreviewed'=>0,'unreviewed_samples'=>[],'total'=>count($rows),'limited'=>$limited,
            'last_id'=>$rows?(int)$rows[count($rows)-1]['id']:max(0,$after)];
        foreach($rows as$row){
            $p=$this->get(Product::class)->find((int)$row['id']);if(!$p)continue;
            $m=$this->get(CategoryMarketplaceMapping::class)->forProduct($p,$mid)?:null;
            if(!$m||empty($m['_override_id'])||(string)$m['marketplace_category_id']!==$target){$out['individual']++;continue;}
            $this->approveProduct($mid,$p,$m,true,$user,['type'=>'override_bulk_review','target'=>$target,
                'note'=>'Ürüne özel Trendyol kategorisi grubu örnek ürünler incelenerek toplu onaylandı.'],$out);
        }
        return $out;
    }
    /** Shared per-product step of the bulk approvals; adds to the counters in $out. */
    private function approveProduct(int $mid,array $p,array $m,bool $includeUnreviewed,int $user,array $evidence,array &$out): void
    {
        if($this->repo->blockedReason($mid,$p)!==null||$this->get(SupplierCatalog::class)->errors($p)){$out['individual']++;return;}
        // A product reviewed before may only be re-approved here if just its mapping changed since;
        // a changed name, description, image or XML attribute still needs an individual review.
        $prior=$this->repo->db->fetchOne('SELECT evidence_json,reviewed_at FROM catalog_content_reviews WHERE store_id=? AND marketplace_id=? AND product_id=?',[$this->repo->store(),$mid,(int)$p['id']]);
        $content=$this->contentHash($p);
        $resolution=$this->get(ProductPublishService::class)->resolveTrendyolAttributes($p,$m);
        if($resolution['errors']){$out['attribute_errors']++;return;}
        $fingerprint=$this->contentFingerprint($p,$m);
        if($prior&&!$this->repo->reviewed($mid,(int)$p['id'],$fingerprint)){
            $proof=json_decode((string)$prior['evidence_json'],true)?:[];
            // Older reviews carry no content hash: accept them only if the product row is unchanged since.
            $unchanged=isset($proof['content_hash'])?hash_equals((string)$proof['content_hash'],$content):strtotime((string)($p['updated_at']??'now'))<=strtotime((string)$prior['reviewed_at']);
            if(!$unchanged){$out['individual']++;return;}
        }elseif(!$prior&&!$includeUnreviewed){
            // Never reviewed: the user must see these products before approving them (second step).
            $out['unreviewed']++;
            if(count($out['unreviewed_samples'])<50)$out['unreviewed_samples'][]=['id'=>(int)$p['id'],'sku'=>(string)$p['sku'],'name'=>(string)$p['name'],'image'=>CatalogAuditPolicy::images($p)[0]??null];
            return;
        }
        if($this->repo->reviewed($mid,(int)$p['id'],$fingerprint)){$out['already']++;return;}
        $this->repo->review($mid,(int)$p['id'],$fingerprint,$evidence+['content_hash'=>$content,'category'=>(string)$m['marketplace_category_id']],$user);
        $out['reviewed']++;
    }
    /** Pure (unit tested): is the product's effective mapping the reviewed category mapping, or an override into the same Trendyol category? */
    public static function coveredByMapping(array $effective,array $mapping): bool
    {
        if(!empty($effective['_override_id']))return (string)($effective['marketplace_category_id']??'')!==''&&(string)$effective['marketplace_category_id']===(string)($mapping['marketplace_category_id']??'');
        return (int)($effective['id']??0)===(int)($mapping['id']??-1);
    }
    public function approve(int $itemId,string $fingerprint,int $user): void
    {
        $mid=$this->marketplace();
        $item=$this->repo->db->fetchOne('SELECT * FROM catalog_audit_items WHERE id=? AND store_id=? AND marketplace_id=?',[$itemId,$this->repo->store(),$mid]);
        if(!$item||empty($item['product_id']))throw new \RuntimeException('Ürün inceleme kaydı bulunamadı.');
        $p=$this->get(Product::class)->find((int)$item['product_id']);$m=$this->get(CategoryMarketplaceMapping::class)->forProduct($p,$mid)?:null;
        if(!$m||!hash_equals($this->contentFingerprint($p,$m),$fingerprint))throw new \RuntimeException('Ürün veya kategori değişti; sayfayı yenileyip yeniden inceleyin.');
        $this->repo->db->beginTransaction();
        try{
            $this->get(SupplierCatalog::class)->acknowledge($p);
            $this->repo->review($mid,(int)$p['id'],$fingerprint,['type'=>'panel_content_review','item_id'=>$itemId,'content_hash'=>$this->contentHash($p)],$user);
            $this->repo->db->commit();
        }catch(\Throwable $e){$this->repo->db->rollBack();throw $e;}
    }
}
