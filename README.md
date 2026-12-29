# Hermes WHOIS

PHP tabanlı WHOIS ve SSL sertifika sorgulama servisi. Arayüzü 2000'li yılların web portalları gibi görünür.

## Özellikler

- WHOIS sorgusu (WHOIS veya RDAP sunucusu olan uzantılar)
- SSL sertifika bilgisi sorgulama
- Veritabanı önbellekleme (WHOIS: 12 saat, SSL: 6 saat)
- IDN (Internationalized Domain Names) desteği
- Retro portal temalı responsive arayüz (harici CSS veya font yüklenmez)

## Docker ile Geliştirme

Yerel geliştirme için önerilen yöntem Docker Compose kullanmaktır. PHP/Apache uygulaması `8560` portunda çalışır, MariaDB verisi proje içindeki `docker-data/` klasöründe saklanır.

```bash
docker compose up --build
```

Uygulama açıldıktan sonra tarayıcıdan şu adrese gidin:

```text
http://localhost:8560
```

Tablolar ilk çalıştırmada otomatik oluşturulur, sonraki sürümlerde verileriniz korunarak güncellenir. Ayrıntılar [Mevcut Veritabanını Yükseltme](#mevcut-veritabanını-yükseltme) bölümündedir.

Yerel geliştirmede boş bir veritabanı ile başlamak isterseniz servisleri durdurup `docker-data/` klasörünü silin. **Bu işlem WHOIS arşivi ve sorgu log'ları dahil bütün verileri kalıcı olarak siler:**

```bash
docker compose down
rm -rf docker-data
docker compose up --build
```

### Docker Doğrulama Komutları

```bash
# PHP syntax kontrolü
docker compose exec hermeswhois-app php -l index.php
docker compose exec hermeswhois-app php -l admin.php
docker compose exec hermeswhois-app php -l whois.php
docker compose exec hermeswhois-app php -l ssl.php

# WHOIS ve SSL endpoint kontrolleri
curl "http://localhost:8560/whois.php?domain=example.com"
curl "http://localhost:8560/ssl.php?domain=example.com"

# PHP ve veritabanı kontrolü (sağlamsa HTTP 200, değilse HTTP 503)
curl "http://localhost:8560/health.php"
```

### Ortam Değişkenleri

| Değişken              | Docker varsayılanı                 | Açıklama                                              |
|:----------------------|:-----------------------------------|:------------------------------------------------------|
| `DB_HOST`             | `hermeswhois-db`                   | MariaDB servis adı                                    |
| `DB_USER`             | `hermes`                           | Veritabanı kullanıcısı                                |
| `DB_PASS`             | `hermes`                           | Veritabanı parolası                                   |
| `DB_NAME`             | `hermeswhois`                      | Veritabanı adı                                        |
| `SITE_URL`            | `http://localhost:8560`            | Yerel uygulama URL'i                                  |
| `DEBUG`               | `true`                             | Hata gösterimi ve debug davranışı                     |
| `TRUSTED_PROXIES`     | -                                  | Sitenin önündeki proxy'lerin IP veya CIDR listesi     |
| `ADMIN_USERNAME`      | `admin`                            | Admin panel kullanıcı adı                             |
| `ADMIN_PASSWORD`      | `admin`                            | Yalnızca debug/local geliştirme için admin parolası   |
| `ADMIN_PASSWORD_HASH` | -                                  | Üretimde önerilen `password_hash()` çıktısı           |
| `ADMIN_COOKIE_SECRET` | `local-dev-admin-cookie-secret...` | Admin cookie imzası için gizli anahtar                |
| `ADMIN_COOKIE_NAME`   | `hermes_admin`                     | Admin cookie adı                                      |
| `ADMIN_COOKIE_TTL`    | `31536000`                         | Admin cookie geçerlilik süresi, saniye cinsinden      |
| `ADMIN_COOKIE_SECURE` | Otomatik                           | `true` ise cookie yalnızca HTTPS üzerinden gönderilir |

`DB_PORT` isteğe bağlıdır, boşsa `3306` kullanılır. Bir `DB_*` değeri boşsa `MYSQL_HOST`, `MYSQL_PORT`, `MYSQL_USER`, `MYSQL_PASSWORD` ve `MYSQL_DATABASE` okunur. Böylece bu adları kullanan bir hosting platformunda ek ayar gerekmez.

### Admin Panel

Admin paneli tek dosyalı `admin.php` üzerinden çalışır. Giriş, çıkış, dashboard, log arama, audit log, cache temizleme, rate-limit görünürlüğü ve ayar ekranı aynı endpoint'e yapılan AJAX istekleriyle yönetilir.

```text
http://localhost:8560/admin.php
```

Panel yalnızca `SITE_URL` değerindeki adresten kullanılabilir. Başka bir adresten gelen istekler HTTP 403 alır.

Yerel Docker geliştirmede varsayılan giriş bilgileri `admin` / `admin` değerleridir. Üretimde plaintext `ADMIN_PASSWORD` yerine `ADMIN_PASSWORD_HASH` kullanılmalıdır:

```bash
php -r 'echo password_hash("your-strong-password", PASSWORD_DEFAULT) . PHP_EOL;'
```

Admin cookie'si imzalıdır, `HttpOnly` ve `SameSite=Strict` olarak ayarlanır, varsayılan olarak 1 yıl geçerlidir. Çıkış yapmak o oturumu, parolayı veya `ADMIN_COOKIE_SECRET` değerini değiştirmek bütün oturumları kapatır. Çıkışlar `admin_audit_log` tablosundaki `logout` kayıtlarından okunur; bu kayıtlar silinirse kapatılan oturumlar yeniden geçerli olabilir.

Aynı IP adresinden 15 dakikada 5, bütün adreslerden 1 dakikada 20 yanlış denemeden sonra giriş geçici olarak reddedilir (HTTP 429). Denemeler `admin_audit_log` tablosunda sayılır; bu tablo yoksa giriş yapılamaz.

Site bir proxy arkasındaysa `TRUSTED_PROXIES` değişkenine proxy adreslerini virgülle ayırarak yazın, örneğin `10.0.0.5,172.16.0.0/12`. Ziyaretçi adresi yalnızca bu proxy'lerden gelen `X-Forwarded-For` değerinden okunur. Değişken boş kalırsa bütün ziyaretçiler proxy'nin adresiyle kaydedilir, giriş ve sorgu sınırlarını paylaşır. Panelin Ayarlar ekranı sunucuya bağlanan adresi ve algılanan IP adresinizi gösterir; doğru ayarda ikincisi kendi adresinizdir.

Dashboard metrikleri mevcut log tablolarından üretilir. Eski kayıtlar kesin cache hit oranı içermez; kesin cache/error metrikleri `query_event_log` tablosuna yeni olaylar yazıldıkça görünür.

### Sorun Giderme

| Belirti                                    | Kontrol                                                                             |
|:-------------------------------------------|:------------------------------------------------------------------------------------|
| Uygulama veritabanına bağlanamıyor         | Docker içinde `DB_HOST` değeri `hermeswhois-db` olmalıdır, `localhost` olmamalıdır. |
| İlk isteklerde veritabanı hazır görünmüyor | `docker compose ps` ile MariaDB servisinin `healthy` olduğunu doğrulayın.           |
| WHOIS sorgusu yanıt vermiyor               | Ağınızın dışarıya TCP/43 bağlantısını engellemediğini kontrol edin.                 |
| SSL sorgusu yanıt vermiyor                 | Hedef alan adının TCP/443 üzerinden erişilebilir olduğunu kontrol edin.             |
| IDN alan adları çözümlenemiyor             | PHP `intl` eklentisinin imajda kurulu olduğunu doğrulayın.                          |
| Şema değişikliği veritabanına yansımıyor   | "Mevcut Veritabanını Yükseltme" bölümündeki komutları çalıştırın.                   |

## Manuel Kurulum

### 1. Gereksinimler

- PHP 8.1+ (`mysqli`, `curl`, `intl`, `openssl`, `mbstring` ve FreeType destekli `gd` eklentileri)
- DejaVu Sans fontu (Debian ve Ubuntu'da `fonts-dejavu-core` paketi). `gd` veya font yoksa paylaşılan bağlantıların kapak görseli çizilemez.
- MariaDB / MySQL
- Apache (`mod_rewrite`, `mod_expires` ve `mod_headers`). Son ikisi yoksa Apache hata vermez, ama tarayıcılar CSS ve JS dosyalarını cache'lemez.

### 2. Yapılandırma

`config.php` aşağıdaki ortam değişkenlerini okur:

```bash
export DB_HOST=localhost
export DB_USER=your_db_user
export DB_PASS=your_db_password
export DB_NAME=your_db_name
export SITE_URL=http://localhost
export DEBUG=true
```

### 3. Veritabanı

```bash
# Boş bir veritabanı oluşturduktan sonra, yukarıdaki ortam değişkenleriyle:
php migrate.php
```

### 4. Apache Virtual Host

```apache
<VirtualHost *:80>
    ServerName hermeswhois.local
    DocumentRoot /path/to/hermeswhois.tr

    <Directory /path/to/hermeswhois.tr>
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

## Sayfa URL Kullanımı

Her sayfanın tek bir adresi vardır:

| Adres               | Sayfa                              |
|:--------------------|:-----------------------------------|
| `/`                 | WHOIS sorgulama                    |
| `/ssl`              | SSL sertifikası sorgulama          |
| `/whois/{alan adı}` | Alan adının WHOIS sonucu           |
| `/ssl/{alan adı}`   | Alan adının SSL sertifikası sonucu |
| `/mcp-kurulumu`     | MCP istemcilerinin kurulumu        |
| `/gizlilik`         | Gizlilik bilgisi                   |

İngilizce sayfalar `/en` ile başlar: `/en`, `/en/ssl`, `/en/whois/{alan adı}`, `/en/ssl/{alan adı}`, `/en/mcp-setup` ve `/en/privacy`. Metinler `lang-tr.php` ve `lang-en.php` dosyalarındadır. Admin paneli yalnızca Türkçedir.

Eski query string adresleri (`/?domain=example.com&type=ssl` gibi) ve `/whois/www.example.com` gibi yazımlar bu adreslere HTTP 301 ile yönlendirilir.

Bu sayfa URL'leri Apache `mod_rewrite` gerektirir. API endpointleri değişmemiştir; programatik kullanım için `whois.php` ve `ssl.php` kullanılmaya devam edilir.

## API Kullanımı

### WHOIS Sorgusu

Programatik kullanımda `GET` isteği gönderin. `POST` yalnızca sitenin kendi arayüzü içindir, çünkü oturuma ait CSRF token ister.

Aynı IP adresi, WHOIS ve SSL için ayrı ayrı, dakikada en çok 30 yeni sorgu başlatabilir. Bir IPv6 ağının (/64) bütün adresleri tek adres sayılır. Cache'ten gelen yanıtlar sayılmaz. Sınır aşılınca API HTTP 429, `Retry-After: 60` ve `{"error":"Too Many Requests"}` döner.

```bash
curl "https://hermeswhois.tr/api/v1/whois?domain=example.com"
```

**Yanıt:**
```json
{
  "main": {
    "domain": "example.com",
    "CreationDate": "1995-08-14",
    "ExpiryDate": "2024-08-13",
    "SponsoringRegistrar": "RESERVED-Internet Assigned Numbers Authority",
    "DNS": "a.iana-servers.net<br>b.iana-servers.net"
  },
  "result": "200",
  "whois": "<raw whois data>",
  "cache": "true"
}
```

### SSL Sorgusu

```bash
curl "https://hermeswhois.tr/api/v1/ssl?domain=example.com"
```

**Yanıt:**
```json
{
  "main": {
    "domain": "example.com",
    "ssl_domain": "*.example.com",
    "issuer": "DigiCert",
    "valid_from_date": "2024-01-01 00:00:00",
    "valid_to_date": "2025-01-01 00:00:00"
  },
  "result": "200",
  "cache": "false"
}
```

## MCP Sunucuları

Yapay zekâ istemcileri siteyi MCP (Streamable HTTP) üzerinden kullanabilir.

### Herkese Açık Sunucu

`/mcp` adresi token istemez:

```bash
claude mcp add --transport http hermeswhois http://localhost:8560/mcp
```

| Araç           | Parametre | Açıklama                                                            |
|:---------------|:----------|:--------------------------------------------------------------------|
| `whois_lookup` | `domain`  | Kayıt bilgisi. Boştaki alan adı için `registered: false` döner      |
| `ssl_lookup`   | `domain`  | Sertifikayı veren kuruluş, geçerlilik tarihleri ve kalan gün sayısı |

MCP sorguları site ile aynı cache'i, log'ları ve dakikada 30 yeni sorgu sınırını kullanır.

### Admin Sunucusu

`/mcp/admin` adresi token ister. Token'ı admin panelinin MCP ekranında oluşturun. Panel onu yalnızca bir kez gösterir, veritabanında yalnızca hash'i durur. Token yoksa hiçbir istek kabul edilmez (HTTP 401).

```bash
claude mcp add --transport http hermeswhois-admin http://localhost:8560/mcp/admin --header "Authorization: Bearer YOUR_TOKEN"
```

Araçlar admin paneliyle aynı veriyi verir: `dashboard`, `query_logs`, `audit_logs`, `ip_activity`, `settings` ve `clear_cache`. Token'a sahip olan herkes cache'i temizleyebilir. Token'ı panelden yenilemek veya iptal etmek eskisini hemen geçersiz kılar. Admin parolasını değiştirmek token'ı iptal etmez.

## Veritabanı Şeması

| Tablo               | Açıklama                                               | Cache TTL |
|:--------------------|:-------------------------------------------------------|:---------:|
| `whois_log`         | Yanıtlanan WHOIS sorguları                             |     -     |
| `whois_response`    | Cache'lenmiş WHOIS yanıtları                           |  12 saat  |
| `whois_archive`     | Eski WHOIS yanıtlarının arşivi                         |     -     |
| `ssl_log`           | Yanıtlanan SSL sorguları                               |     -     |
| `ssl_response`      | Cache'lenmiş SSL yanıtları                             |  6 saat   |
| `query_event_log`   | Her sorgunun sonucu; sorgu sınırı da buradan sayılır   |     -     |
| `admin_audit_log`   | Admin girişleri, çıkışları ve panelde yapılan işlemler |     -     |
| `admin_mcp_token`   | Admin MCP token'ının hash'i, en çok bir satır          |     -     |
| `lookup_domains`    | Her alan adının sorgu sayısı ve son sorgu zamanı       |     -     |
| `lookup_hours`      | Her saatteki WHOIS ve SSL sorgu sayısı                 |     -     |
| `schema_migrations` | Bu veritabanında çalışan şema değişiklikleri           |     -     |

Süresi dolan WHOIS kayıtları silinmez, yeni sorgular geldikçe `whois_archive` tablosuna taşınır. Admin panelindeki temizlik de WHOIS kayıtlarını bu tabloya taşır. Tablo yıllara göre partition'lara ayrılmıştır. SSL kayıtları 30 gün sonra silinir.

### Mevcut Veritabanını Yükseltme

Şema değişiklikleri `migrations/` klasöründeki numaralı SQL dosyalarındadır. `migrate.php`, bir veritabanında daha önce çalışmamış dosyaları sırayla çalıştırır. Hangi dosyaların çalıştığını `schema_migrations` tablosu tutar.

- Docker'da script, container her açıldığında Apache'den önce kendiliğinden çalışır. Bir hata olursa container açılmaz ve hata log'a yazılır.
- Manuel kurulumda siteyi kapatın, yeni kodu yükleyin, `php migrate.php` komutunu çalıştırın ve siteyi açın.
- Yarıda kesilen bir çalıştırma, sonraki çalıştırmada kaldığı yerden devam eder. Aynı anda yalnızca bir çalıştırma iş yapar.
- Script'ten önceki sürümlerin veritabanları da yükselir. Hiçbir kayıt silinmez. 253 karakterden uzun alan adları ve 43 karakterden uzun IP metinleri kısalır.

3 milyon kayıtlık eski bir veritabanında yükseltme MariaDB 11.4'te yaklaşık 1,5 dakika, MySQL 9'da 1 dakika 48 saniye sürdü.

Yeni bir şema değişikliği için `migrations/` klasörüne sıradaki numarayla yeni bir dosya ekleyin. Daha önce çalışmış bir dosyayı değiştirmeyin. `make test-migrations` komutu, migrasyonları boş bir veritabanında ve ilk sürümün veritabanında, MySQL 9 ve MariaDB 11.4 ile dener.

`main` branch'ine her push'ta GitHub Actions aynı testi çalıştırır. Testler geçerse commit `production` branch'ine taşınır. Sunucunuz yalnızca bu branch'i deploy ederse hatalı bir migrasyon canlıya ulaşmaz.

Veritabanının veriye ayırdığı bellek (`innodb_buffer_pool_size`) varsayılan olarak 128 MB'dır. Milyonlarca kayıtta, sunucuda boş RAM varsa bu değeri büyütün.

#### Kullanılmayan Sütunu Kaldırma

`DomainStatusTimestamp` sütunu yalnızca eski bir sürümden yükselen veritabanlarında vardır ve artık kullanılmıyor. Kaldırmak isteğe bağlıdır. Yeni kodu yükledikten sonra sütunun boş olduğunu kontrol edin. İki sorgu da `0` dönmelidir:

```sql
SELECT COUNT(*) FROM whois_response WHERE DomainStatusTimestamp <> '';
SELECT COUNT(*) FROM whois_archive WHERE DomainStatusTimestamp <> '';
```

Ardından sütunu iki tablodan da kaldırın. İki tablonun sütunları aynı olmalıdır, yoksa eski kayıtlar arşive taşınamaz:

```sql
ALTER TABLE whois_response DROP COLUMN DomainStatusTimestamp;
ALTER TABLE whois_archive DROP COLUMN DomainStatusTimestamp;
```

## Dosya Yapısı

```
├── index.php          # Ana arayüz (WHOIS + SSL tabs)
├── mcp-guide.php      # MCP kurulum sayfası
├── privacy.php        # Gizlilik sayfası
├── site-files.php     # robots.txt, sitemap.xml ve llms.txt
├── share-image.php    # Paylaşılan bağlantıların kapak görseli
├── layout.php         # Sayfaların ortak başlığı ve menüsü
├── lang-tr.php        # Türkçe sayfa metinleri
├── lang-en.php        # İngilizce sayfa metinleri
├── admin.php          # AJAX tabanlı admin panel
├── whois.php          # WHOIS API endpoint
├── ssl.php            # SSL API endpoint
├── mcp.php            # Herkese açık MCP sunucusu
├── admin-mcp.php      # Token'lı admin MCP sunucusu
├── mcp-protocol.php   # MCP protokolü (ortak kod)
├── health.php         # Health check endpoint'i
├── js/app.js          # Frontend logic (vanilla JS)
├── css/retro.css      # Retro portal teması (site ve admin panel)
├── config.php         # Env tabanlı yapılandırma
├── migrate.php        # Veritabanını güncel şemaya getiren komut
├── migrations/        # Numaralı şema değişiklikleri
├── data.json          # WHOIS alan eşleştirme desenleri
├── public_suffix_list.dat  # Alan adı uzantıları listesi
├── rdap_servers.json  # Uzantıların RDAP sunucuları
├── .htaccess          # Apache yönlendirme kuralları
└── images/            # Favicon ve logo dosyaları
```

### RDAP Sunucuları

`.uk`, `.app` ve `.dev` gibi WHOIS sunucusu olmayan uzantıların kaydı RDAP ile alınır (HTTPS, TCP/443). Sunucu adresleri `rdap_servers.json` dosyasındadır. Listeyi yenilemek için:

```bash
make update-rdap
```

### Uzantı Listesi

WHOIS sorgusunda alt alan adı yazılırsa ana alan adı sorgulanır, örneğin `mail.google.com` için `google.com`. Uzantılar `public_suffix_list.dat` dosyasından okunur. Listeyi yenilemek için:

```bash
make update-suffixes
```

## Lisans

MIT. `public_suffix_list.dat`, [Public Suffix List](https://publicsuffix.org/) projesinin değiştirilmemiş kopyasıdır ve MPL 2.0 lisanslıdır.
