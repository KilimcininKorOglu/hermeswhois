# Hermes WHOIS

WHOIS ve SSL sertifikası sorgulama servisi. PHP ile yazılmıştır, arayüzü 2000'li yılların web portalları gibi görünür.

Canlı site: [whois.hermestech.uk](https://whois.hermestech.uk)

## Özellikler

- **WHOIS sorgusu:** Kayıt firması, kayıt ve bitiş tarihleri, DNS sunucuları ve durum kodları. WHOIS sunucusu olmayan uzantılarda kayıt RDAP ile alınır. İkisi de yoksa sorgu yapılamaz.
- **SSL sorgusu:** Sertifikayı veren kuruluş, geçerlilik tarihleri ve kapsanan alan adları.
- **Boşta mı kontrolü:** Kayıtlı olmayan alan adı için sitede, API'de ve MCP'de ayrı bir yanıt döner.
- **Türkçe ve İngilizce arayüz:** Telefonda da çalışır, dışarıdan CSS, font veya script yüklemez.
- **Açık ve koyu tema:** Site ve admin paneli cihazın temasına uyar. Header'daki düğme temayı değiştirir.
- **JSON API:** Token istemez.
- **MCP sunucuları:** Biri herkese açık, biri token'lı admin sunucusu.
- **Admin paneli:** İstatistikler, sorgu kayıtları, işlem kaydı, IP yoğunluğu, cache temizleme, MCP token'ı ve ayarlar.
- **Cache:** WHOIS yanıtları 12 saat, SSL yanıtları 6 saat saklanır. Süresi dolan WHOIS kayıtları arşive taşınır.
- **IDN desteği:** `münchen.de` gibi alan adları sorgulanabilir.
- **Paylaşım görselleri:** Paylaşılan bir sonuç bağlantısının kapağında sorgulanan alan adı yazar.

## Docker ile Çalıştırma

```bash
docker compose up --build
```

Site `http://localhost:8560` adresinde açılır. Bu porta yalnızca kendi bilgisayarınızdan erişilir. Tablolar ilk açılışta kendiliğinden oluşur, veriler `docker-data/` klasöründe durur.

Kod dosyaları container'a bağlanır, bu yüzden çoğu değişiklik yeniden build istemez. `Dockerfile` değişirse yeniden build gerekir.

Boş bir veritabanıyla başlamak için `docker-data/` klasörünü silin. **Bu işlem WHOIS arşivi ve sorgu log'ları dahil bütün yerel verileri kalıcı olarak siler:**

```bash
docker compose down
rm -rf docker-data
docker compose up --build
```

## Sayfalar

| Türkçe              | İngilizce              | Sayfa                              |
|:--------------------|:-----------------------|:-----------------------------------|
| `/`                 | `/en`                  | WHOIS sorgulama                    |
| `/ssl`              | `/en/ssl`              | SSL sertifikası sorgulama          |
| `/whois/{alan adı}` | `/en/whois/{alan adı}` | Alan adının WHOIS sonucu           |
| `/ssl/{alan adı}`   | `/en/ssl/{alan adı}`   | Alan adının SSL sertifikası sonucu |
| `/mcp-kurulumu`     | `/en/mcp-setup`        | MCP istemcilerinin kurulumu        |
| `/gizlilik`         | `/en/privacy`          | Gizlilik bilgisi                   |

Her sayfanın tek bir adresi vardır. `/?domain=example.com&type=ssl` ve `/whois/www.example.com` gibi yazımlar bu adreslere HTTP 301 ile yönlendirilir.

Arama motorları yalnızca sabit sayfaları listeler, sonuç sayfaları `noindex` gönderir. `/robots.txt`, `/sitemap.xml` ve `/llms.txt` dosyaları `SITE_URL` değerinden üretilir.

WHOIS sorgusunda alt alan adı yazılırsa ana alan adı sorgulanır, örneğin `mail.google.com` için `google.com`. SSL sorgusu yazılan adresin kendisine bağlanır.

Ana sayfa son 10 başarılı sorguyu listeler. Kayıtlı olmayan alan adları ve SSL ile sorgulanan alt alan adları bu listede görünmez.

Ziyaretçinin seçtiği tema `theme` adlı cookie'de 1 yıl saklanır. 2024'ten eski tarayıcılar yalnızca açık temayı gösterir.

## API

| Endpoint                              | Açıklama                                                      |
|:--------------------------------------|:--------------------------------------------------------------|
| `GET /api/v1/whois?domain={alan adı}` | WHOIS kaydı                                                   |
| `GET /api/v1/ssl?domain={alan adı}`   | SSL sertifikası                                               |
| `GET /health.php`                     | PHP ve veritabanı çalışıyorsa HTTP 200, çalışmıyorsa HTTP 503 |

Programlardan `GET` isteği gönderin. `POST` yalnızca sitenin kendi arayüzü içindir, çünkü oturuma ait CSRF token ister. `/whois.php` ve `/ssl.php` adresleri de aynı yanıtı verir.

### WHOIS Yanıtı

```bash
curl "https://whois.hermestech.uk/api/v1/whois?domain=example.com"
```

```json
{
  "main": {
    "domain": "example.com",
    "domainCode": "example.com",
    "CreationDate": "1995-08-14",
    "CreationDateTimestamp": 808372800,
    "ExpiryDate": "2027-08-13",
    "ExpiryDateTimestamp": 1818129600,
    "UpdatedDate": "2026-08-14",
    "SponsoringRegistrar": "RESERVED-Internet Assigned Numbers Authority",
    "RegistrarURL": "http://res-dom.iana.org",
    "Registrant": "404",
    "DomainStatus": "clientdeleteprohibited<br>clienttransferprohibited<br>clientupdateprohibited",
    "DNS": "ELLIOTT.NS.CLOUDFLARE.COM<br>HERA.NS.CLOUDFLARE.COM",
    "DNSSEC": "signedDelegation",
    "RegistrantContactEmail": "404"
  },
  "result": "200",
  "whois": "<ham WHOIS kaydı>",
  "cache": "true"
}
```

- `"404"` değeri, kayıtta bu bilginin olmadığını gösterir.
- Birden çok değer `<br>` ile ayrılır.
- `domainCode`, alan adının ASCII biçimidir. IDN adlarda `xn--` ile yazılır.
- `cache`, yanıtın cache'ten gelip gelmediğini gösterir ve metin olarak döner (`"true"` veya `"false"`).

### SSL Yanıtı

```bash
curl "https://whois.hermestech.uk/api/v1/ssl?domain=example.com"
```

```json
{
  "main": {
    "domain": "example.com",
    "ssl_domain": "example.com",
    "issuer": "Cloudflare TLS Issuing ECC CA 3",
    "issuer_organization": "SSL Corporation",
    "valid_from_timestamp": 1795564114,
    "valid_to_timestamp": 1803340388,
    "serial_number": "77288510DF7E2B1D5B1EBC349A11DB61",
    "hash": "9cef4dea",
    "version": 2,
    "alt_names": "DNS:example.com, DNS:*.example.com",
    "valid_from_date": "2026-11-24 23:48:34",
    "valid_to_date": "2027-02-22 23:53:08"
  },
  "result": "200",
  "cache": "true"
}
```

Süresi dolmuş veya güvenilmeyen bir sertifikada sertifika bilgisi değil, `SSL Connection Failed` hatası döner.

### Hatalar ve Sorgu Sınırı

Başarısız sorguların çoğunda da HTTP 200 döner, bu yüzden sonucu JSON'dan okuyun:

| HTTP | Yanıt                                               | Anlamı                                                            |
|:-----|:----------------------------------------------------|:------------------------------------------------------------------|
| 200  | `{"result": "Invalid Domain"}`                      | Alan adı geçersiz veya sorgulanamaz                               |
| 200  | `{"unregistered": "unregistered", "domain": "..."}` | Alan adı kayıtlı değil                                            |
| 200  | `{"error": "..."}`                                  | Sorgu tamamlanamadı, mesaj nedenini yazar                         |
| 429  | `{"error": "Too Many Requests"}`                    | Sorgu sınırı aşıldı, `Retry-After` kaç saniye bekleneceğini yazar |
| 503  | `{"error": "Database Connection failed"}`           | Veritabanı çalışmıyor                                             |

Kayıtlı olmayan bir alan adı her zaman satın alınamaz. Kayıt defteri bazı adları ayırmış olabilir.

Aynı IP adresi, WHOIS ve SSL için ayrı ayrı, dakikada en çok 30 yeni sorgu başlatabilir. Bir IPv6 ağının (/64) bütün adresleri tek adres sayılır. Cache'ten gelen yanıtlar sayılmaz.

## MCP Sunucuları

Yapay zekâ istemcileri siteyi MCP (Streamable HTTP) üzerinden kullanabilir. Claude, ChatGPT, Cursor, VS Code, Codex CLI ve Gemini CLI için kurulum adımları sitedeki `/mcp-kurulumu` sayfasındadır.

### Herkese Açık Sunucu

`/mcp` adresi token istemez:

```bash
claude mcp add --transport http hermeswhois https://whois.hermestech.uk/mcp
```

| Araç           | Parametre | Açıklama                                                                         |
|:---------------|:----------|:---------------------------------------------------------------------------------|
| `whois_lookup` | `domain`  | Alan adı boşta mı, kimde ve ne zaman bitiyor. Boştaysa `registered: false` döner |
| `ssl_lookup`   | `domain`  | Sertifikayı veren kuruluş, geçerlilik tarihleri ve kalan gün sayısı              |

MCP sorguları site ile aynı cache'i, log'ları ve sorgu sınırını kullanır.

### Admin Sunucusu

`/mcp/admin` adresi token ister. Token'ı admin panelinin MCP ekranında oluşturun. Panel onu yalnızca bir kez gösterir, veritabanında yalnızca hash'i durur. Token yoksa hiçbir istek kabul edilmez (HTTP 401).

```bash
claude mcp add --transport http hermeswhois-admin http://localhost:8560/mcp/admin --header "Authorization: Bearer YOUR_TOKEN"
```

Araçlar admin paneliyle aynı veriyi verir: `dashboard`, `query_logs`, `audit_logs`, `ip_activity`, `settings` ve `clear_cache`. Token'a sahip olan herkes cache'i temizleyebilir. Token'ı panelden yenilemek veya iptal etmek eskisini hemen geçersiz kılar. Admin parolasını değiştirmek token'ı iptal etmez.

## Admin Paneli

Panel `/admin.php` adresindedir. Yerel Docker kurulumunda kullanıcı adı ve parola `admin` / `admin` olur.

- Panel yalnızca `SITE_URL` değerindeki adresten kullanılabilir. Başka bir adresten gelen işlemler HTTP 403 alır.
- Oturum cookie'si imzalıdır ve varsayılan olarak 1 yıl geçerlidir. Çıkış yapmak o oturumu, parolayı veya `ADMIN_COOKIE_SECRET` değerini değiştirmek bütün oturumları kapatır.
- Aynı IP adresinden 15 dakikada 5, bütün adreslerden 1 dakikada 20 yanlış denemeden sonra giriş geçici olarak reddedilir (HTTP 429).
- Giriş denemeleri, çıkışlar, cache temizlemeleri ve token değişiklikleri `admin_audit_log` tablosunda tutulur. Bu tablo yoksa giriş yapılamaz. `logout` kayıtları silinirse kapatılan oturumlar yeniden geçerli olabilir.

## Ortam Değişkenleri

Bütün ayarlar ortam değişkenlerinden okunur.

| Değişken              | Docker Compose değeri              | Açıklama                                                                 |
|:----------------------|:-----------------------------------|:-------------------------------------------------------------------------|
| `DB_HOST`             | `hermeswhois-db`                   | Veritabanı sunucusu                                                      |
| `DB_PORT`             | -                                  | Veritabanı portu, boşsa `3306`                                           |
| `DB_USER`             | `hermes`                           | Veritabanı kullanıcısı                                                   |
| `DB_PASS`             | `hermes`                           | Veritabanı parolası                                                      |
| `DB_NAME`             | `hermeswhois`                      | Veritabanı adı                                                           |
| `SITE_URL`            | `http://localhost:8560`            | Sitenin adresi. CORS yalnızca bu adrese izin verir                       |
| `DEBUG`               | `true`                             | PHP hatalarını sayfada gösterir. Hatalar her durumda log'a yazılır       |
| `TRUSTED_PROXIES`     | -                                  | Sitenin önündeki proxy'lerin virgülle ayrılmış IP veya CIDR listesi      |
| `ADMIN_USERNAME`      | `admin`                            | Panelin kullanıcı adı. Boşsa kimse giriş yapamaz                         |
| `ADMIN_PASSWORD`      | `admin`                            | Düz metin parola. Yalnızca `DEBUG` açıkken ve hash yokken geçerlidir     |
| `ADMIN_PASSWORD_HASH` | -                                  | Parolanın `password_hash()` çıktısı                                      |
| `ADMIN_COOKIE_SECRET` | `local-dev-admin-cookie-secret...` | Panel cookie'sini imzalayan gizli anahtar                                |
| `ADMIN_COOKIE_NAME`   | -                                  | Panel cookie'sinin adı, boşsa `hermes_admin`                             |
| `ADMIN_COOKIE_TTL`    | -                                  | Oturum süresi (saniye), boşsa `31536000`                                 |
| `ADMIN_COOKIE_SECURE` | -                                  | Cookie'nin yalnızca HTTPS ile gönderilmesi. Boşsa siteye göre belirlenir |

Bir `DB_*` değeri boşsa `MYSQL_HOST`, `MYSQL_PORT`, `MYSQL_USER`, `MYSQL_PASSWORD` ve `MYSQL_DATABASE` okunur. Böylece bu adları kullanan bir hosting platformunda ek ayar gerekmez.

`docker-compose.yml` yalnızca değeri yazılı olan değişkenleri container'a verir. Diğerlerini kullanmak için dosyaya ekleyin.

## Canlıya Alma

`docker-compose.yml` yerel geliştirme içindir, içindeki parolalar herkese açıktır. Canlı sunucuda aynı `Dockerfile` ile build edin. Container `8080` portunu dinler ve bir MariaDB 11.8 veya MySQL 9 veritabanı ister.

1. `SITE_URL` değerine sitenin gerçek adresini yazın, örneğin `https://whois.example.com`.
2. `DEBUG` değerini `false` yapın.
3. `ADMIN_USERNAME` ve `ADMIN_PASSWORD_HASH` değerlerini girin. Parolanın hash'ini şu komut üretir:

   ```bash
   php -r 'echo password_hash("your-strong-password", PASSWORD_DEFAULT) . PHP_EOL;'
   ```

4. `ADMIN_COOKIE_SECRET` için uzun ve rastgele bir değer kullanın, örneğin `openssl rand -hex 32` çıktısını.
5. Site bir proxy arkasındaysa `TRUSTED_PROXIES` değerine proxy adreslerini yazın, örneğin `10.0.0.5,172.16.0.0/12`. Bu değer boş kalırsa bütün ziyaretçiler proxy'nin adresiyle kaydedilir ve aynı sorgu sınırını paylaşır. Panelin Ayarlar ekranı algılanan IP adresinizi gösterir. Doğru ayarda bu sizin adresinizdir.

Proxy, HTTPS isteklerinde `X-Forwarded-Proto: https` başlığını göndermelidir. Site bu isteklere `Strict-Transport-Security` başlığıyla yanıt verir ve tarayıcılar bir yıl boyunca siteye yalnızca HTTPS ile bağlanır.

Tarayıcılar HTTP/2 ile cookie'leri ayrı satırlarda gönderebilir. Proxy bunları `; ` ile tek bir `Cookie` satırında birleştirmelidir. Birleştirmezse doğru parolayla girişten sonra yeniden giriş ekranı açılır.

Sunucunun dışarıya TCP/43 (WHOIS) ve TCP/443 (IANA, RDAP ve SSL) bağlantısı açık olmalıdır.

### Alan Adını Değiştirme

Kodda sabit bir site adresi yoktur, bütün adresler `SITE_URL` değerinden üretilir. Veritabanı aynı kalır, kayıtları taşımak gerekmez.

1. Yeni alan adının DNS kaydını sunucuya yönlendirin.
2. Yeni alan adını proxy'ye veya web sunucusuna ekleyin ve SSL sertifikasını alın.
3. `SITE_URL` değerini yeni adresle değiştirin ve uygulamayı yeniden başlatın. Eski değer kalırsa admin paneli yeni adresten girişi reddeder, `sitemap.xml` ve paylaşım bağlantıları da eski adresi gösterir.
4. Eski alan adını, sayfa yolunu ve parametreleri koruyarak HTTP 301 ile yenisine yönlendirin. Örneğin `/whois/example.com` yeni sitede de `/whois/example.com` adresine gitmelidir.
5. Bu README'deki canlı site, API ve MCP adreslerini güncelleyin.

Yönlendirmeyi ve eski alan adının SSL sertifikasını en az bir yıl açık tutun. Paylaşılmış bağlantılar ve arama sonuçları bu sürede eski adresi kullanabilir. Siteyi daha önce açmış tarayıcılar da `Strict-Transport-Security` nedeniyle eski adrese yalnızca HTTPS ile bağlanır.

MCP istemcilerinde ve API kullanan programlarda adresi yenileyin, çünkü her program yönlendirmeyi izlemez. Admin panelinde yeni adresten yeniden giriş yapmak gerekir.

Geçişten sonra şunları kontrol edin:

- `/robots.txt` ve `/sitemap.xml` yeni adresi gösteriyor.
- Bir WHOIS ve bir SSL sorgusu sonuç veriyor.
- Admin paneline giriş yapılabiliyor.
- Eski adresteki bir sonuç sayfası, yeni adresteki aynı sayfaya yönleniyor.

## Manuel Kurulum

### 1. Gereksinimler

- PHP 8.1+ (`mysqli`, `curl`, `intl`, `openssl`, `mbstring` ve FreeType destekli `gd` eklentileri)
- DejaVu Sans fontu (Debian ve Ubuntu'da `fonts-dejavu-core` paketi). `gd` veya font yoksa paylaşım görselleri çizilemez.
- MySQL veya MariaDB
- Apache (`mod_rewrite`, `mod_expires` ve `mod_headers`). Son ikisi yoksa Apache hata vermez, ama cache ve HTTPS başlıkları gönderilmez.

### 2. Apache

```apache
<VirtualHost *:80>
    ServerName hermeswhois.local
    DocumentRoot /path/to/hermeswhois

    <Directory /path/to/hermeswhois>
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

[Ortam değişkenlerini](#ortam-değişkenleri) hem Apache'nin hem komut satırının okuyabileceği şekilde tanımlayın.

### 3. Veritabanı

Boş bir veritabanı oluşturun, sonra tabloları kurun:

```bash
php migrate.php
```

## Veritabanı

| Tablo               | Açıklama                                               | Cache TTL |
|:--------------------|:-------------------------------------------------------|:---------:|
| `whois_log`         | Yanıtlanan WHOIS sorguları                             |     -     |
| `whois_response`    | Cache'teki WHOIS yanıtları                             |  12 saat  |
| `whois_archive`     | Eski WHOIS yanıtlarının arşivi                         |     -     |
| `ssl_log`           | Yanıtlanan SSL sorguları                               |     -     |
| `ssl_response`      | Cache'teki SSL yanıtları                               |  6 saat   |
| `query_event_log`   | Her sorgunun sonucu, sorgu sınırı da buradan sayılır   |     -     |
| `admin_audit_log`   | Admin girişleri, çıkışları ve panelde yapılan işlemler |     -     |
| `admin_mcp_token`   | Admin MCP token'ının hash'i, en çok bir satır          |     -     |
| `lookup_domains`    | Her alan adının sorgu sayısı ve son sorgu zamanı       |     -     |
| `lookup_hours`      | Her saatteki WHOIS ve SSL sorgu sayısı                 |     -     |
| `schema_migrations` | Bu veritabanında çalışan şema değişiklikleri           |     -     |

WHOIS kayıtları silinmez. Süresi dolan veya panelden temizlenen kayıtlar `whois_archive` tablosuna taşınır, bu tablo yıllara göre partition'lara ayrılmıştır. 30 günden eski SSL kayıtları, yeni sorgular geldikçe silinir. Log tabloları kendiliğinden silinmez.

MariaDB ve MySQL, veri için varsayılan olarak 128 MB bellek ayırır (`innodb_buffer_pool_size`). Milyonlarca kayıtta, sunucuda boş RAM varsa bu değeri büyütün.

### Mevcut Veritabanını Yükseltme

Şema değişiklikleri `migrations/` klasöründeki numaralı SQL dosyalarındadır. `migrate.php`, bu veritabanında daha önce çalışmamış dosyaları sırayla çalıştırır.

- Docker'da script, container her açıldığında Apache'den önce kendiliğinden çalışır. Hata olursa container açılmaz ve hata log'a yazılır.
- Manuel kurulumda siteyi kapatın, yeni kodu yükleyin, `php migrate.php` komutunu çalıştırın ve siteyi açın.
- Yarıda kesilen bir çalıştırma, sonraki çalıştırmada kaldığı yerden devam eder. Aynı anda yalnızca bir çalıştırma iş yapar.
- Script'ten önceki sürümlerin veritabanları da yükselir. Hiçbir kayıt silinmez. 253 karakterden uzun alan adları ve 43 karakterden uzun IP metinleri kısalır.

3 milyon kayıtlık eski bir veritabanında yükseltme MariaDB 11.4'te yaklaşık 1,5 dakika, MySQL 9'da 1 dakika 48 saniye sürdü.

#### Kullanılmayan Sütunu Kaldırma

`DomainStatusTimestamp` sütunu yalnızca eski bir sürümden yükselen veritabanlarında vardır ve artık kullanılmıyor. Kaldırmak isteğe bağlıdır. Önce sütunun boş olduğunu kontrol edin, iki sorgu da `0` dönmelidir:

```sql
SELECT COUNT(*) FROM whois_response WHERE DomainStatusTimestamp <> '';
SELECT COUNT(*) FROM whois_archive WHERE DomainStatusTimestamp <> '';
```

Ardından sütunu iki tablodan da kaldırın. İki tablonun sütunları aynı olmalıdır, yoksa eski kayıtlar arşive taşınamaz:

```sql
ALTER TABLE whois_response DROP COLUMN DomainStatusTimestamp;
ALTER TABLE whois_archive DROP COLUMN DomainStatusTimestamp;
```

## Geliştirme

| Komut                  | Açıklama                                                                              |
|:-----------------------|:--------------------------------------------------------------------------------------|
| `make lint`            | PHP syntax, PHP ve JavaScript fonksiyon karmaşıklığı. `php` ve `lizard` gerekir       |
| `make test-migrations` | Image'ı, migrasyonları ve sayfaları MariaDB 11.8 ve MySQL 9 ile dener. Docker gerekir |
| `make update-suffixes` | Alan adı uzantılarının listesini yeniler (`public_suffix_list.dat`)                   |
| `make update-rdap`     | RDAP sunucularının listesini yeniler (`rdap_servers.json`)                            |

Yeni bir şema değişikliği için `migrations/` klasörüne sıradaki numarayla yeni bir dosya ekleyin. Daha önce çalışmış bir dosyayı değiştirmeyin. Yeni sürüm açılana kadar eski sürüm aynı veritabanını kullanabilir, bu yüzden bir sütunu ancak sonraki bir sürümde kaldırın veya yeniden adlandırın.

`main` branch'ine her push'ta GitHub Actions ilk iki kontrolü çalıştırır. Kontroller geçerse commit `production` branch'ine taşınır. Sunucunuz yalnızca bu branch'i deploy ederse hatalı bir migrasyon canlıya ulaşmaz.

### Sürümler

Sürüm numarası `config.php` içindeki `APP_VERSION` değerindedir. Sayfaların footer'ı ve MCP sunucuları bu değeri gösterir. Her sürümün `vX.Y.Z` biçiminde bir Git tag'i vardır, değişiklikler [CHANGELOG.md](CHANGELOG.md) dosyasında yazar.

### Dosya Yapısı

```text
├── index.php               # Sorgu ve sonuç sayfaları
├── mcp-guide.php           # MCP kurulum sayfası
├── privacy.php             # Gizlilik sayfası
├── layout.php              # Sayfaların ortak başlığı ve menüsü
├── page-parts.php          # Site ile admin panelinin ortak parçaları (tema ve kayan yazı)
├── theme.php               # Ziyaretçinin tema seçimini kaydeden adres
├── lang-tr.php             # Türkçe metinler
├── lang-en.php             # İngilizce metinler
├── js/app.js               # Sorguları gönderen ve sonucu gösteren script
├── js/theme.js             # Tema düğmesi
├── css/retro.css           # Site ve admin panelinin görünümü
├── site-files.php          # robots.txt, sitemap.xml ve llms.txt
├── share-image.php         # Paylaşım görselleri
├── whois.php               # WHOIS API
├── ssl.php                 # SSL API
├── mcp.php                 # Herkese açık MCP sunucusu
├── admin-mcp.php           # Admin MCP sunucusu
├── mcp-protocol.php        # İki MCP sunucusunun ortak kodu
├── admin.php               # Admin paneli
├── health.php              # PHP ve veritabanı kontrolü
├── config.php              # Ayarlar ve ortak fonksiyonlar
├── migrate.php             # Veritabanını güncelleyen script
├── migrations/             # Numaralı şema değişiklikleri
├── data.json               # WHOIS kayıtlarındaki etiketlerin eşleştirmesi
├── public_suffix_list.dat  # Alan adı uzantıları
├── rdap_servers.json       # Uzantıların RDAP sunucuları
├── .htaccess               # Adres yönlendirmeleri, cache ve güvenlik kuralları
├── images/                 # İkonlar ve paylaşım görselleri
├── Dockerfile              # Canlı sunucuda da kullanılan image
├── docker-compose.yml      # Yerel geliştirme ortamı
├── Makefile                # Kontrol ve güncelleme komutları
├── CHANGELOG.md            # Sürümlerdeki değişiklikler
└── .github/                # CI ve migrasyon testi
```

## Sorun Giderme

| Belirti                                        | Kontrol                                                                             |
|:-----------------------------------------------|:------------------------------------------------------------------------------------|
| Uygulama veritabanına bağlanamıyor             | Docker içinde `DB_HOST` değeri `localhost` değil, `hermeswhois-db` olmalıdır        |
| Container açılmıyor                            | `docker compose logs hermeswhois-app` çıktısında `Migration failed` satırını arayın |
| WHOIS sorgusu yanıt vermiyor                   | Ağınız dışarıya TCP/43 bağlantısını engelliyor olabilir                             |
| SSL sorgusu `SSL Connection Failed` döndürüyor | Sitenin TCP/443 portu kapalı veya sertifikası geçersiz olabilir                     |
| Alt sayfalar HTTP 404 döndürüyor               | Apache'de `mod_rewrite` ve `AllowOverride All` açık olmalıdır                       |
| Bütün ziyaretçiler aynı IP ile görünüyor       | `TRUSTED_PROXIES` değerine proxy'nizin adresini yazın                               |
| Admin paneli HTTP 403 döndürüyor               | Tarayıcıdaki adres `SITE_URL` ile aynı olmalıdır                                    |
| Doğru parolayla giriş ekranı yeniden açılıyor  | Proxy, ayrı `Cookie` satırlarını tek satırda birleştirmelidir                       |

## Lisans

[MIT](LICENSE). `public_suffix_list.dat`, [Public Suffix List](https://publicsuffix.org/) projesinin değiştirilmemiş kopyasıdır ve MPL 2.0 lisanslıdır.
