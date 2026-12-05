# 503 ve kaynak kullanımı — çözüm ve optimizasyon planı

Hazırlanma: 04.12.2026. Uygulama: sunum sonrasında. Bu belge canlıda hiçbir şeyi değiştirmez.

## Ne oldu

04.12.2026 ~17:50'de `/dashboard` 503 verdi, birkaç dakikada kendiliğinden düzeldi. Uygulama dashboard'da 503 üretmez. Hata, hosting'in CloudLinux kaynak sınırından geldi:

| Sınır | Değer | 04.12'deki aşım |
|---|---|---|
| CPU | %50 (yarım çekirdek) | 29 kez |
| Bellek | 1 GB | 1 kez (16:00–17:00) |
| Giriş süreci (EP) | 20 | 0 |
| Süreç (NPROC) | 100 | 0 |

CPU sınırı aşılınca sunucu yavaşlatıyor, kuyruğa giren web istekleri zaman aşımına uğrayınca 503 dönüyor.

## Kök nedenler (günlüklerden ölçülen)

1. **Stok/fiyat işleri dakikalarca sürüyor ve çoğunlukla boşa çalışıyor.**
   `queue-worker.log` (04.12): 1.079 işleyiciden 233'ü 120 sn'den uzun, en uzunu 477 sn.
   Uzun işleyicilerin tamamı stok ya da fiyat işi:

   | İş | Günlük adet | Ortalama süre | Örnek sonuç |
   |---|---|---|---|
   | price_sync, mağaza 14 | 36 | 395 sn | 15.719 üründen 137 gönderildi |
   | stock_sync, mağaza 14 | 89 | 297 sn | 0 gönderildi |
   | price_sync, mağaza 1 | 36 | 222 sn | 5.429 üründen 602 gönderildi |
   | stock_sync, mağaza 1 | 72 | 209 sn | 841 üründen 0 gönderildi |

   Sebep, `StockSyncService::syncMarketplace` içinde Trendyol için her seferinde çağrılan
   `listingReconciler->run(true)`: gönderilecek değişiklik olmasa bile mağazanın **bütün ilan listesini Trendyol'dan sayfa sayfa yeniden okuyor**. İstek sınırlayıcı (`TrendyolRequestLimiter`) sayfalar arasında bekletiyor. Ardından `refreshLegacyStock()` ve ürün başına `productModel->find()` (N+1 sorgu) geliyor. Fiyat tarafı da ürünlerin tamamını gezip %99'unu atlıyor.

2. **İşleyiciler üst üste biniyor.** Cron her dakika yeni `queue_worker.php` başlatıyor. `--max-seconds=50` yalnız işler *arasında* kontrol ediliyor, uzun bir işin ortasında kesmiyor. Aynı anda 5 işleyiciye kadar çıkılıyor (en yüksek: 13:37). Her biri `public/index.php` ile bütün uygulamayı yüklüyor.

3. **Her dakika 6 PHP süreci açılıyor.** `queue_enqueue`, `queue_worker`, `sync_xml_profiles`, `sync_publish_batches`, `catalog_audit` ve `supplier_catalog` işlerinin hepsi `* * * * *`. Çoğu her dakika yalnızca "yapacak iş var mı" diye bakıp çıkıyor, ama her seferinde uygulamanın tamamını yüklüyor.

4. **Canlı DEBUG günlüğü.** `Logger` `LOG_LEVEL` tanımlı değilse DEBUG'a düşüyor. Canlıda günde ~100 MB günlük yazılıyor, çoğu her Trendyol isteğinin DEBUG satırı. Bu da ek disk G/Ç ve CPU demek.

## Plan

### Aşama 0 — UYGULANDI 04.12.2026 20:27–20:30

Yapılanlar:
- Canlı `.env`: `LOG_LEVEL=DEBUG` → `LOG_LEVEL=WARNING` (yalnız bu satır). 20:38'den sonra günlüğe DEBUG yazılmıyor. Değişiklikten önce başlamış iki uzun iş 20:32 ve 20:38'de bitene kadar eski ayarla yazdı.
- `queue_worker` cron'u: `flock -n ~/tmp/queue-worker-1.lock … || flock -n ~/tmp/queue-worker-2.lock …`. Aynı anda en fazla 2 işleyici çalışıyor (önce 5'e çıkıyordu).
- `catalog_audit`, `supplier_catalog` ve `sync_publish_batches` cron'larının başına `flock -n ~/tmp/<ad>.lock` eklendi.
- Doğrulama: kilit dosyaları oluştu, işleyiciler sipariş/stok/fiyat işlerini tamamlamaya devam ediyor, `/login` 200.

Geri alma:
- `.env`: `public_html/pazaryeri.trendmaxtr.com/.env.yedek-20261204` dosyasını `.env` üstüne kopyala.
- Cron: eski satırlar `~/crontab-yedek-20261204.txt` dosyasında. cPanel → Cron Jobs'ta ilgili satırın başındaki `/usr/bin/flock -n …lock ` kısmını sil. İşleyici satırında `||` ile başlayan ikinci yarıyı da sil.

Not: cPanel `Fileman/save_file_content` çağrısı `FormData` (multipart) ile gönderilince satır sonlarını CRLF'e çeviriyor. `URLSearchParams` ile gönder. (`.env` yükleyici satırları `trim` ettiği için o kısa sürede bir şey bozulmadı.)

Aşama 0 sırasında görülen, henüz ele alınmamış konular:
- **Canlıda `APP_DEBUG=true` vardı** (`APP_ENV=production` iken). 04.12.2026 20:41'de onayla `APP_DEBUG=false` yapıldı (yalnız bu satır; yedek: `.env.yedek-20261204-appdebug`). Etkisi: `display_errors` kapalı, hata sayfası ayrıntı yerine hata kimliği gösteriyor; hatalar günlüğe yazılmaya devam ediyor. Panel ve işleyiciler sonrasında normal.
- **Trendyol bağlantı zaman aşımları.** Mağaza 14'te 20:22–20:37 arasında çok sayıda `Connection timed out` / `Operation timed out` oldu ve tekrar denemeler işi uzattı. Uzun stok işlerinin bir sebebi de bu.
- **Mağaza 1 fiyat işi her seferinde aynı 602 ürünü gönderiyor** (`sent 602, skipped 4827`, gün boyu aynı). Gönderilenler "gönderildi" olarak işaretlenmiyor gibi. Aşama 1'de incelenmeli.

#### Aşama 0 orijinal planı
- [ ] Canlı `.env`'e `LOG_LEVEL=WARNING` ekle (`.env.example` zaten öyle). Günlük birkaç MB'a iner.
- [ ] İşleyici cron'una tek örnek kilidi: `flock -n /home2/trendmax/tmp/queue_worker.lock php …queue_worker.php …`. Önceki işleyici sürerken yenisi başlamaz. Tek işleyici günde ~1.000 işe yetiyor (çoğu iş 1 sn'nin altında). İstenirse iki kilit dosyasıyla en fazla 2 işleyiciye izin verilir.
- [ ] Aynı `flock -n` önekini `catalog_audit`, `supplier_catalog` ve `sync_publish_batches` cron'larına da ekle. Bunların kendi içinde de kilit var, ama önek PHP hiç açılmadan çıkmayı sağlar.
- **Ölçüt:** 24 saat sonra cPanel → Resource Usage'da CPU fault sayısı (bugün 29) ve en yüksek eş zamanlı işleyici sayısı (bugün 5).

### Aşama 1 — stok/fiyat işini hafiflet · CANLIYA ALINDI 04.12.2026 22:53

Yapılanlar (yerelde):
- **Katalog okuması önbellekte** (`app/Services/TrendyolCatalogSnapshot.php`). Stok ve fiyat işleri Trendyol ilan listesini en fazla saatte bir okur; aradaki işler son okumanın sonucunu (`storage/cache/trendyol-catalog-<mağaza>.json`) kullanır. Süre `.env`'de `TRENDYOL_CATALOG_MAX_AGE_MINUTES` ile değişir; `0` önbelleği kapatır (eski davranış). Elle başlatılan senkron her zaman taze okur. Aynı mağazanın iki işi aynı anda eskimiş kayıt görürse ikincisi bekleyip birincinin okumasını kullanır.
  - Plan 6 saat diyordu; 1 saat seçildi. Okuma, dışarıdan (Trendyol panelinden) değişen stok/fiyatı ve yeni eşleşen ilanları da düzeltiyor; 1 saat bunları geciktirmeden okuma sayısını mağaza başına günde ~110–125'ten ~24'e indirir.
  - Doğruluk: Trendyol'a gönderilen değişiklik hâlâ yalnız katalogda görülünce damgalanır. Aradaki işler henüz doğrulanmamış kalemleri yeniden gönderir (tek küçük istek); reddedilen değişiklik eskisi gibi tekrar denenir.
- **N+1 kalktı.** `Product::findManyByIds` ürünleri 1.000'lik tek sorgularla okur. Trendyol stok işinde ürün satırı hiç okunmuyor (JOIN'den geliyor).
- **Fiyat motoru toplu modda** (`PriceRuleEngine::beginBatch/endBatch`). Bir iş boyunca fiyat kuralları, ürün bazlı kural alanları, XML profil ayarları ve pazaryeri kaydı bir kez okunur. Ölçüm (geçici MariaDB, 400 ürün, her kural türü): eski yol 2.047 sorgu, yeni yol 19 sorgu; 400 fiyatın tamamı birebir aynı.
- **Fiyat işi zaten değişene göre gönderiyordu**; asıl yük her ürün için atılan sorgulardı. Hesap artık bellekte yapıldığı için ayrı bir "delta" sorgusuna gerek kalmadı.
- **Mağaza 1'in 602 ürünü:** sebep kodda görünmüyor. Trendyol fiyat gönderiminin sonucu hiç okunmuyordu. Artık her fiyat gönderiminden sonra Trendyol'un reddettiği kalemler ve en sık sebepler `WARNING` olarak günlüğe yazılıyor (sayımlar ve damgalar değişmedi). Canlıya alındıktan sonraki ilk fiyat işinde sebep görülecek.
- Testler: `tests/TrendyolCatalogSnapshotTest.php` (7 test). Tüm paket: 183 test geçti (33'ü yerel DB/sahte Trendyol istediği için atlandı). Ek olarak geçici MariaDB'de stok ve fiyat işleri uçtan uca çalıştırıldı.

Canlıya alma: 04.12.2026 22:53'te `canliya-al.sh pazaryeri yukle` ile 8 dosya yüklendi ve geri okunarak doğrulandı; site 200. Yükleme öncesi yedek: `trendmax-teslim/deploy/pazaryeri/canli-yedek-20261204-225323`. Kontrolde 4 dosya "FARKLI" çıktı; fark yalnız satır sonuydu (canlıda CRLF), içerik repodakiyle aynıydı. Kod repoda henüz commit edilmedi.
İlk ölçüm (04.12.2026 22:58–23:10, `queue-worker.log`):
- Önbelleği dolduran ilk turlar kataloğu baştan okudu: mağaza 14 stok 22:58→23:02:42 (~4,5 dk, önbellek dosyası 6,3 MB), mağaza 1 stok 23:02→~23:04. Sonuçlar öncekiyle aynı (mağaza 14: 0 gönderildi / 124 atlandı / 20 bekliyor; mağaza 1: 0 / 841).
- Önbellekten okuyan fiyat işleri 1 dakikanın altında bitti: mağaza 14 (önce ort. 395 sn) ve mağaza 1 (önce ort. 222 sn).
- Mağaza 1 fiyat sonucu birebir aynı: 602 gönderildi / 4.827 atlandı. Mağaza 14'te Trendyol 225, Hepsiburada 86 gönderildi; aynı mağazada yüklemeden önce 20:48'de de benzer bir sıçrama vardı (75 / 256). Bu, tedarikçi fiyat değişikliğiyle uyumlu; Hepsiburada'nın 12 bin ürününden yalnız 86'sının gönderilmesi fiyat hesabının değişmediğini gösteriyor.
- Yüklemeden sonra uygulama günlüğünde yeni hata yok (yalnız önceden de olan, mağaza 13'ün eksik API bilgisi hatası).
- 602 ürünün red sebebi henüz görünmedi: gönderimden hemen sonra Trendyol'un sonucu hazır olmadığı için uyarı yazılmadı. Sebebi görmek için sonucu birkaç saniye sonra okumak ya da `sync_publish_batches` gibi sonradan kontrol eden bir yol gerekebilir.

İlk yükleme şekli: `trendmax-teslim/deploy/canliya-al.sh pazaryeri kontrol` → `yukle`. Değişen dosyalar: `app/Services/TrendyolCatalogSnapshot.php` (yeni), `app/Services/Sync/StockSyncService.php`, `app/Services/Sync/PriceSyncService.php`, `app/Services/PriceRuleEngine.php`, `app/Services/Marketplace/TrendyolService.php`, `app/Models/Product.php`, `app/Models/MarketplaceProduct.php`, `app/Models/PriceRule.php`. Veritabanı değişikliği yok.
Geri alma: `canliya-al.sh pazaryeri geri-al`, ya da yalnız önbelleği kapatmak için `.env`'e `TRENDYOL_CATALOG_MAX_AGE_MINUTES=0`.
**Ölçüt:** canlıda stock_sync / price_sync süresi 200–400 sn'den (önbellekli turlarda) 30 sn altına; gönderilen/hatalı sayıları bugünküyle aynı düzeyde.

### Aşama 2 — cron yükünü azalt · ÖLÇÜLDÜ, PLAN DEĞİŞTİ 05.12.2026

Canlı cron günlüklerinden 04.12.2026 ölçümü:

| Cron | 04.12'de | Not |
|---|---|---|
| `sync_publish_batches` | 286 tur, toplam **76.511 sn (~21 saat)**, medyan 292 sn | 244 turda aynı sonuç: 45 sorulan, 45 "hâlâ işleniyor", "kimlik çakışması" |
| `catalog_audit` | 888 dakikada iş yaptı (~15 saat), 381 dakika bekledi | 43.544 ilanlık tam tur ~45 dk; bitince 15 dk dinlenip baştan başlıyor |
| `sync_xml_profiles` | 1.440 açılış, 25'inde iş var | Boştayken anında çıkıyor |
| `queue_enqueue` | her dakika, birkaç saniye | Boştayken anında çıkıyor |

Sonuç: dakikalık açılışlar (planın ilk maddesi) ölçülebilir bir yük değil. `queue_worker` zaten CLI'da yönlendirme yapmadan, yalnız container kurup dönüyor (`public/index.php`, `PHP_SAPI === 'cli'`). Asıl yük iki uzun iş:

1. **Gönderim sonucu kontrolü · CANLIYA ALINDI 05.12.2026 01:10.** Mağaza 14'te 4 saatten eski, Trendyol'da kalıcı "kimlik çakışması" olan 45 ürün yüzünden `TrendyolPendingPublishResolver` her 5 dakikada onaylı + onaysız bütün kataloğu okuyordu. Artık yalnız süresi dolmuş sonuçlar için tam okuma en fazla **saatte bir** yapılır (`TRENDYOL_RECEIPT_CATALOG_MINUTES`, varsayılan 60, `0` = eski davranış). Okuma başarısız olursa 15 dakika sonra tekrar denenir. Yeni gönderimin SUCCESS/FAILED sonucu ve kullanıcının seçip gönderdiği ürünler eskisi gibi hemen okur. Aradaki turlarda bu satırlar "bekliyor" kalır, hiçbir kayıt değişmez. Beklenen: ~21 saat/gün → ~2 saat/gün.
   - Testler: `tests/TrendyolReceiptCatalogGateTest.php` (5 test); tüm paket 188 test geçti (33 atlandı). Geçici MariaDB'de kapalı porta karşı: ilk tur okumayı denedi, hemen sonraki tur 0,00 sn'de erteledi, kullanıcı gönderimi ve 1 saat sonraki tur yeniden okudu; `sync_error` değerleri değişmedi.
   - Değişen dosyalar: `app/Services/TrendyolPendingPublishResolver.php`, `app/Services/ProductPublishService.php`.
   - Canlıya alma: `canliya-al.sh pazaryeri yukle`, yedek `canli-yedek-20261205-011031`, site 200. Kontrolde `TrendyolPendingPublishResolver.php` yalnız satır sonu (CRLF) yüzünden FARKLI çıktı; beklenen değer canlı kopyaya göre düzeltildi.
   - İlk ölçüm (`publish-batches.log`): 01:15 turu kataloğu tam okudu (174 sn, ilk okuma beklendiği gibi); 01:20 turu aynı 45 ürünü 1 sn'de "bekliyor" bıraktı. Önce her 5 dakikalık tur ~290 sn sürüyordu.
   - Geri alma: `canliya-al.sh pazaryeri geri-al`, ya da `.env`'e `TRENDYOL_RECEIPT_CATALOG_MINUTES=0`.
   - Ayrıca bakılmalı: 45 ürünün kimlik çakışmasının kendisi (aynı barkod hem onaylı hem onaysız listede mi?). Çözülürse bu satırlar bekleyişten çıkar.
2. **Katalog denetimi · CANLIYA ALINDI 05.12.2026 11:24.** Ölçüm (05.12 sabah): tam tur ~20 dk (43.551 kayıt; iki tam Trendyol katalog okuması, XML indirmesi), ardından 15 dk dinlenme, günde ~35 tur. 09:25–11:18 arasında 10.236 görsel indirdi, Trendyol'a 1 stok isteği gönderdi. Stok kapatma zaten stok senkronunun işi (05.12'de doğrulandı: satıştaki 1.584 stoksuz ilanın hepsi Trendyol'da 0). Değişiklik: tamamlanan turdan sonra 3 saat bekleme (`CatalogAuditService::REST`, `.env` `CATALOG_AUDIT_REST_MINUTES`; 15 = eski davranış), süre veritabanı saatiyle ölçülür; başarısız tur 5 dk sonra yeniden dener; Katalog Kontrolü sayfasındaki not ayarlanan süreyi gösterir. Beklenen: günlük çalışma ~12 saatten ~2–3 saate. Yedek `trendmax-teslim/deploy/pazaryeri/canli-yedek-20261205-112427`; geri alma `./canliya-al.sh pazaryeri geri-al`.

Planın ilk maddeleri (ertelendi, düşük kazanç):
- [ ] Tek bir `cron/scheduler.php` her dakika bir kez açılsın ve hangi işin zamanı geldiyse onu çalıştırsın. Böylece dakikada 6 PHP açılışı 1'e iner.
- [ ] `queue_worker.php` uygulamayı `public/index.php` yerine yalnız gereken container'la (CLI bootstrap) yüklesin.
- [ ] Sık çalışmasına gerek olmayanlar seyrekleşsin: `supplier_catalog` ve `catalog_audit` 5–10 dakikada bir.

### Aşama 3 — izleme ve güvence
- [ ] `/ops/health` dış izlemeye (UptimeRobot vb.) bağlansın; 503 olunca anında haber gelsin.
- [ ] Ops sağlık ekranına "son 1 saatte 120 sn'den uzun işleyici" sayısı eklensin.
- [ ] Aşama 1'den sonra fault'lar sürerse hosting'den CPU limitini %100'e çıkarmasını iste (paket yükseltme). Bu, ilk çare değil, son çare.

## Sıra ve risk
Aşama 0 tek başına üst üste binmeyi ve DEBUG yükünü keser; büyük olasılıkla 503'leri durdurur. Geri almak kolay (cron satırını eski haline döndür). Aşama 1 asıl kazancı getirir, ama stok/fiyat doğruluğuna dokunduğu için önce yerelde test edilip `canliya-al.sh` ile yüklenmeli. Canlıya yükleme mesai dışında ve büyük XML aktarımlarıyla çakışmayan bir saatte yapılmalı.

## Hepsiburada otomatik gönderim (05.12.2026, mağaza 14 için açık)

**Sorun:** Trendyol'a yeni ürünü katalog denetimi otomatik gönderiyor; Hepsiburada'ya yalnız elle yapılan toplu gönderim gidiyor. 05.12'de 15.723 Trendyol ilanına karşılık 12.187 Hepsiburada ilanı vardı. 1.415 ürün Hepsiburada'ya hiç gönderilmemişti, 1.977 ürün de eksik zorunlu özellik yüzünden duruyordu (en çok Biblo: Boy, En, Paket İçeriği).

**Değişiklik:** `App\Services\Publish\HepsiburadaAutoPublish` + `cron/hb_auto_publish.php`. Paneldeki toplu gönderimin kullandığı `ProductPublishService::publishProducts` yolunu kullanır. Seçim:
- Trendyol'da satışta olan ürünler.
- Gönderilecek stoğu 0'dan büyük olanlar (Hepsiburada stok payı düşülür; XML'de stoğu yok sayılanlar hariç).
- Hepsiburada'da satışta olmayan, sonucu beklenmeyen ve elle kapatılmamış ürünler.
- Hata almış ürünler 72 saat geçmeden yeniden denenmez.
- Hiç denenmemiş ürünler önce gönderilir.

Mağaza başına 3 saatte bir, en fazla 100 ürün gönderilir (50'lik iki parti), yani günde en fazla 800 ürün.

**Ayarlar (.env):**
- `HB_AUTO_PUBLISH_STORES`: boşsa kapalı; örneğin `14`.
- `HB_AUTO_PUBLISH_MINUTES`: varsayılan 180.
- `HB_AUTO_PUBLISH_LIMIT`: varsayılan 100, en fazla 500.
- `HB_AUTO_PUBLISH_RETRY_HOURS`: varsayılan 72.

`--dry --store=14` hiçbir şey göndermeden yalnız sayar.

**Açmak için:** dosyaları yükle, `.env`'e `HB_AUTO_PUBLISH_STORES=14` ekle, crontab'a `*/15 * * * * php cron/hb_auto_publish.php >> storage/logs/hb-auto-publish.log 2>&1` satırını ekle. **Geri almak için:** `.env` satırını sil; iş kendiliğinden durur.

**Test:** 4 birim testi yazıldı. Seçim sorgusu yerel MariaDB'de 10 örnek ürünle denendi; yalnız beklenen 2 ürün seçildi ve sıralama doğru çıktı.

**Canlı durum:** 05.12.2026 22:47'de yüklendi (yedek `canli-yedek-20261205-224654`), 23:26'da mağaza 14 için açıldı (`.env` yedeği `.env.yedek-20261205-hbauto`; cron `*/15` ve `flock`). Açmadan önceki sayım: 3.331 aday; bunların 1.396'sı hiç denenmemiş, 1.935'i eski hatalı. İlk tur 23:30'da çalıştı: 100 adaydan 38'i gönderildi, 62'si eksik özellik yüzünden durdu (çoğu Kupalar "Parça Sayısı"). Gönderilenlerin Hepsiburada onayı henüz görülmedi.
