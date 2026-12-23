# bahricanli/eyazisma

<p align="center">
  <a href="https://github.com/bahricanli/eyazisma/actions/workflows/tests.yml"><img src="https://github.com/bahricanli/eyazisma/actions/workflows/tests.yml/badge.svg" alt="tests"></a>
  <a href="https://scorecard.dev/viewer/?uri=github.com/bahricanli/eyazisma"><img src="https://api.scorecard.dev/projects/github.com/bahricanli/eyazisma/badge" alt="OpenSSF Scorecard"></a>
  <a href="https://github.com/bahricanli/eyazisma/releases/latest"><img src="https://img.shields.io/github/v/release/bahricanli/eyazisma" alt="Latest release"></a>
  <a href="https://github.com/bahricanli/eyazisma/actions/workflows/tests.yml"><img src="https://img.shields.io/badge/PHP-8.4%20tested-777BB4?logo=php&logoColor=white" alt="PHP 8.4"></a>
  <a href="https://packagist.org/packages/bahricanli/eyazisma"><img src="https://img.shields.io/packagist/dt/bahricanli/eyazisma" alt="Packagist downloads"></a>
  <a href="https://laravel.com"><img src="https://img.shields.io/badge/Laravel-compatible-FF2D20?logo=laravel&logoColor=white" alt="Laravel compatible"></a>
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-MIT-blue" alt="MIT"></a>
  <a href="https://github.com/sponsors/bmericc"><img src="https://img.shields.io/badge/sponsor-%E2%9D%A4-ea4aaa?logo=githubsponsors" alt="Sponsor"></a>
</p>

PHP ile **e-Yazışma Paketi** (`.eyp`) oluşturma, okuma ve doğrulama: güncel 2.x ve hâlâ dolaşımda olan 2.0 öncesi (1.x) paketler. Çekirdek saf PHP'dir; Laravel için servis sağlayıcı ve facade ile gelir.

Paket yapısı Cumhurbaşkanlığı'nın yayımladığı [e-Yazışma Teknik Rehberi](https://www.tccb.gov.tr/resmiyazisma/eyp/dokumanlar/) sürüm 2.0 / 2.1'e göre üretilir.

## Kapsam

| Yapar | Yapmaz |
|---|---|
| Şifresiz paket üretir: üst yazı, üstveri, ekler, `Core`, özetler; 2.x ya da 1.x yapısında | Özel anahtar ya da PIN tutmaz; imza değeri dışarıda (HSM, akıllı kart, uzak/mobil imza) üretilir |
| CAdES-BES ve EPES üretir (iki aşamalı, harici imzalama dahil); imzaya zaman damgası ekleyip CAdES-T'ye, ardından canlı toplanan OCSP/CRL kanıtıyla CAdES-C + X Long'a (EYP P4 imzası) yükseltir | X Long üzerine ATSv2 arşiv damgası ekleyip CAdES-A'ya (EYP mührü) yükseltir ve yeniler. Bağımsız doğrulayıcılarla (EU DSS, Kamu SM) çapraz doğrulanmadı |
| Gerçek CAdES'i profil profil **tespit eder** (BES, EPES, T, C, X Long, A/ATSv2) ve yalnız kanıtla doğrulananı raporlar | ATSv3 / ATSHashIndex doğrulamaz ya da üretmez (ETSI yeni üretimde ATSv3'ü önerir; ATSv2 yalnız EYP uyumu için üretilir); mobil imza operatörü, MSSP ya da SOAP entegrasyonu içermez |
| Paketi okur ve rehberin kurallar listesine göre denetler (yapısal), EYP 2.x için sıkı profil denetimi yapar | Yapısal geçerlilik nitelikli imza ya da hukuki geçerlilik anlamına gelmez |
| Sertifika yolunu denetler: zincir, basicConstraints, keyUsage, EKU, kritik uzantılar, yaprak ve ara sertifikaların OCSP/CRL iptali | Kök sertifika taşımaz; delta/dolaylı CRL, nameConstraints ve politika işleme desteklenmez (sonuç `belirsiz` olur) |
| RFC 3161 zaman damgası alır (TÜRKTRUST HTTP Basic, Kamu SM `identity` başlığı); SSRF'e karşı sertleştirilmiş HTTP istemcisi | Şifreli paket (`.eyps`) ve güncelleme paketini (`.eypg`) işlemez |
| Paketi imza adımları arasında kaydedip sürdürür | Paraf özeti ve paraf imzası üretmez; PDF imzalamaz ya da doğrulamaz |

Rehbere göre geçerli bir 2.x paket için **nitelikli elektronik imza** (P4, CAdES-X Long) ve kurumun **elektronik mührü** (P4, CAdES-A) gerekir. 1.x pakette mühür isteğe bağlıdır. İmza da mühür de bu kütüphanenin dışında sağlanır.

Kütüphanenin uygulamalar, Go imza köprüsü ve mobil imza planıyla ilişkisi için [docs/proje-yapisi.md](docs/proje-yapisi.md) dosyasına bakın.

## Kurulum

```bash
composer require bahricanli/eyazisma
```

PHP 8.4+, `ext-dom`, `ext-libxml`, `ext-zlib` gerekir. `ext-zip` gerekmez.

## Kullanım

Paket üç adımda tamamlanır; her adımın çıktısı bir sonrakinin imzalanacak girdisidir.

### 1. Paketi oluştur

```php
use BahriCanli\EYazisma\Dosya;
use BahriCanli\EYazisma\Enums\DagitimTuru;
use BahriCanli\EYazisma\Model\KurumKurulus;
use BahriCanli\EYazisma\Model\TuzelSahis;
use BahriCanli\EYazisma\Paket;

$paket = Paket::yeni()
    ->konu('Şenlik daveti')
    ->olusturan(TuzelSahis::mersis('0123456789012345', 'Örnek Derneği'))
    ->dagitim(new KurumKurulus('24301050', 'Adalet Bakanlığı'))
    ->dagitim(new KurumKurulus('24322010', 'Sağlık Bakanlığı'), DagitimTuru::Bilgi)
    ->dogrulamaAdresi('https://ornek.org.tr/belge-dogrula')
    ->ustYazi(Dosya::yoldan('yazi.pdf'))
    ->ek(Dosya::yoldan('rapor.pdf'), ad: 'Çalışma raporu')
    ->fizikselEk('İki adet CD')
    ->olustur();

$paket->kaydet($dizin.'/'.$paket->dosyaAdi());   // [BelgeId].eyp
```

- Belge Id verilmezse üretilir; aynı zamanda belge doğrulama kodudur.
- Oluşturan ve dağıtımdaki taraflar `KurumKurulus` (DETSİS kodlu kamu kurumu), `TuzelSahis` (dernek, şirket; MERSİS no) ya da `GercekSahis` olabilir.
- Üst yazı rehbere göre PDF/A olmalıdır; kütüphane dosyayı dönüştürmez.
- `ek(..., imzasiz: true)` eki paket özetine sokmadan ekler; `hariciEk()` paket dışındaki bir adresi gösterir.

### CAdES üretimi ve harici imzalama (0.4.0)

Kütüphane özel anahtara dokunmadan CAdES-BES/EPES üretir. İmza iki aşamalıdır: önce imzalanacak veri hazırlanır, imza değeri dışarıda üretilir, sonra eklenir.

```php
use BahriCanli\EYazisma\Cades\CadesOlusturucu;
use BahriCanli\EYazisma\Cades\ImzaPolitikasi;
use BahriCanli\EYazisma\Cades\Sertifika;
use BahriCanli\EYazisma\Enums\ImzaAlgoritmasi;

$sertifika = Sertifika::pemden($imzaciPem);
// Politika özetini resmî politika belgesinden siz verirsiniz; kütüphane gömmez.
$politika = new ImzaPolitikasi(ImzaPolitikasi::P4_OID, $politikaOzeti, 'sha256');

$hazirlik = CadesOlusturucu::hazirla($paket->paketOzeti(), $sertifika, ImzaAlgoritmasi::RsaSha256, $politika, zincir: $araSertifikalar);

$imzalanacak = $hazirlik->imzalanacakVeri();      // ya da imzalanacakOzet() (önceden özetlenmiş girdi)
$durum = $hazirlik->serilestir($gizliAnahtar);    // HMAC'li, sürümlü; özel anahtar/PIN içermez

$imzaDegeri = /* HSM, kart ya da uzak imza: RSA için ham imza, ECDSA için DER Ecdsa-Sig-Value */;

$cades = CadesOlusturucu::tamamla($hazirlik, $imzaDegeri);   // imzayı doğrular, sonra ekler
```

`serilestir()` çıktısı saklanıp `CadesHazirlik::coz($metin, $gizliAnahtar)` ile geri yüklenebilir; böylece kullanıcı onayı beklenen (asenkron) imzalar için ara durum tutulur. RSA PKCS#1 v1.5, RSA-PSS ve ECDSA desteklenir, yeni imzada SHA-1 yoktur.

Mevcut `Imzalayici` sözleşmesiyle uyum için `CadesImzalayici` kullanılır; `Paket::imzala()` ve `Paket::muhurle()` değişmeden çalışır. Bir `ZamanDamgasiSaglayici` verilirse sonuç CAdES-T olur; ayrıca bir `SertifikaDenetleyici` (`uzunDonem`) verilirse iptal kanıtı canlı toplanıp CAdES-C + X Long'a (EYP P4 imzası) yükseltilir:

```php
use BahriCanli\EYazisma\Cades\CadesImzalayici;

$imzalayici = new CadesImzalayici($hariciImzalayici, $sertifika, ImzaAlgoritmasi::RsaSha256, $politika, $araSertifikalar, damga: $zds);
$paket->imzala($imzalayici, $nihaiUstveri);
```

Sürüm 0.4.0, yerel anahtarla imza için `YerelAnahtarImzalayici` içerir (bellekteki PEM anahtar; RSA PKCS#1 v1.5; serileştirilemez). Üretimde HSM/kart/uzak imza için kendi `HariciImzalayici` uygulamanızı yazın.

### Profil tespiti ve yükseltme

```php
use BahriCanli\EYazisma\Cades\CadesProfilDenetleyici;
use BahriCanli\EYazisma\Cades\CadesProfilYukseltici;
use BahriCanli\EYazisma\Enums\ArsivZamanDamgasiSurumu;
use BahriCanli\EYazisma\Enums\CadesProfili;

foreach (CadesProfilDenetleyici::incele($cades) as $imzaci) {
    $imzaci->ulasilan();                  // CadesProfili: bes, epes, t, c, x-uzun, a ...
    $imzaci->durum(CadesProfili::T);      // dogrulandi | mevcut | gecersiz | eksik
    $imzaci->bulgular;                    // neden
}

$t  = CadesProfilYukseltici::tyeYukselt($cades, $zds);        // BES/EPES -> T
$xl = CadesProfilYukseltici::xUzunYukselt($t, $denetleyici);   // T -> C + X Long
$a  = CadesProfilYukseltici::arsivYukselt($xl, $zds, ArsivZamanDamgasiSurumu::AtsV2);   // X Long -> A (mühür)
```

Her imzacı ayrı değerlendirilir. `dogrulandi` yalnız kanıt denetlendiyse verilir (T için damga imzası, özeti ve TSA EKU; C/X Long için başvuruların sertifika ve iptal değerleriyle eşleşmesi; A için ATSv2 arşiv damgası). Nitelik var ama doğrulanamıyorsa `mevcut`, denetimden geçmediyse `gecersiz`; üst profiller bu durumda sağlanmış sayılmaz. Yükseltme imzalı nitelikleri ve imza değerini bayt düzeyinde korur, geçersiz imzayı yükseltmeyi reddeder ve doğrulanmış T varsa yeni damga harcamaz.

**Zaman damgası sunucusu güveni:** `CadesProfilDenetleyici::incele($cades, $denetleyici)` ya da `$paket->profilDenetle($denetleyici)` bir `SertifikaDenetleyici` alırsa T ve arşiv damgalarının sunucu sertifikasının zinciri ve iptali damga anına göre denetlenir. Geçersizse profil `gecersiz`, kanıt eksikse `mevcut` olur; denetleyici verilmezse bulgu bunu "değerlendirilmedi" diye açıkça yazar. `xUzunYukselt` ve `arsivYukselt` bu denetimi kendi denetleyicileriyle yapar.

**CAdES-A hakkında:** ATSv2 (`id-aa-ets-archiveTimestampV2`) özet girdisi iki gerçek EYP paketiyle doğrulandı; kural `docs/cades-standards.md` §8'dedir. ATSv3 / ATSHashIndex için gerçek örnek ve Kamu SM P4 uyumu doğrulanmadığından desteklenmez; ATSv3 içeren imza yalnız "mevcut" raporlanır. İki gerçek EYP 2.x örneğinde imza X Long, mühür A olarak tespit edildi; bu, resmî doğrulayıcılarla çapraz doğrulamanın yerini tutmaz.

### 2. İmzala

```php
use BahriCanli\EYazisma\Model\GercekSahis;
use BahriCanli\EYazisma\Model\Imza;
use BahriCanli\EYazisma\Model\Kisi;
use BahriCanli\EYazisma\Model\NihaiUstveri;

$paket = Paket::ac($yol);

$imzalanacak = $paket->paketOzeti();          // bu içerik e-imzayla imzalanır
$cades = /* CAdES tümleşik imza (DER) */;

$paket->imzaEkle($cades, new NihaiUstveri(
    tarih: new DateTimeImmutable,
    belgeNo: '2026/41',
    imzalar: [new Imza(new GercekSahis(new Kisi('Ayşe', 'Yılmaz'), gorev: 'Yönetim Kurulu Başkanı'), amac: 'Onay')],
))->kaydet($yol);
```

İmza **tümleşik** olmalıdır: imza bloğu paket özetini kendi içinde taşır. Belgenin tarihi ve sayısı EYP 2.0'dan beri nihai üstveridedir, bu yüzden imzayla birlikte verilir.

### 3. Mühürle

```php
$paket = Paket::ac($yol);

$muhurlenecek = $paket->nihaiOzet();          // bu içerik e-mühürle imzalanır
$paket->muhurEkle(/* CAdES tümleşik mühür */)->kaydet($yol);

$paket->asama();                              // PaketAsamasi::Tamamlandi
```

### Birden çok imzacı

Rehbere göre pakette tek "Elektronik İmza" bileşeni bulunur; birden çok imzacı aynı CAdES bloğunun içinde yer alır. İmzacılar paket özetini ayrı ayrı imzalayabilir, bloklar sonra birleştirilir:

```php
use BahriCanli\EYazisma\Cades\Cades;

$sertifikalar = Cades::imzacilar($cades, $paket->paketOzeti());   // imza bu içeriği imzalamış mı; imzacıların sertifikaları
$sertifikalar[0]->tckn();                                          // nitelikli sertifikada konu seri numarası

$paket->imzaEkle(Cades::birlestir($birinci, $ikinci), $nihaiUstveri);
```

`imzacilar()` yalnız imzanın matematiğine ve imzalanan içeriğe bakar; sertifika zinciri, iptal durumu, zaman damgası ve CAdES profili denetlenmez. `ext-openssl` gerekir.

İmza ve mührü kodla atabiliyorsanız `Imzalayici` sözleşmesini uygulayın:

```php
use BahriCanli\EYazisma\Contracts\Imzalayici;

$paket->imzala($imzalayici, $nihaiUstveri)->muhurle($muhurleyici);
```

### 2.0 öncesi (1.x) paket

2.0 öncesi paketler hâlâ gönderilip alınıyor. `surum('1.3')` o yapıda paket üretir: tarih ve sayı imzalanan üstverinin parçasıdır ve baştan verilir, bileşen başına tek özet alınır, paket imzayla tamamlanır, mühür gerekmez.

```php
$paket = Paket::yeni()
    ->surum('1.3')
    ->belge(new DateTimeImmutable('2026-10-08'), '06-061-115-2026-22')
    ->konu('Şenlik daveti')
    ->olusturan(TuzelSahis::mersis('0123456789012345', 'Örnek Derneği'))
    ->dagitim(new KurumKurulus('24301050', 'Adalet Bakanlığı'))
    ->ustYazi(Dosya::yoldan('yazi.pdf'))
    ->olustur();

$paket->imzaEkle($cades, new NihaiUstveri($tarih, '06-061-115-2026-22', [$imza]));   // imza bilgileri "Belge İmza" bileşenine yazılır
$paket->asama();                                                                       // PaketAsamasi::Tamamlandi
```

2.0 ile gelen alanlar (doğrulama adresi, dosya planı, KEP adresi, birim kodu) 1.x pakete yazılmaz; "Yok" güvenlik kodu ve "Acele" ivedilik eski karşılıklarıyla (TSD, IVD) yazılır.

### Okuma

```php
$paket = Paket::ac('gelen.eyp');

$paket->ustveri()->konu;
$paket->ustveri()->dagitimlar;
$paket->nihaiUstveri()?->belgeNo;
$paket->ustYazi()->icerik;

foreach ($paket->ustveri()->ekler as $ek) {
    $dosya = $paket->ekDosyasi($ek->id);      // dahili elektronik dosya değilse null
}
```

Okuma iki kuşakta da aynıdır: `$paket->surum()` kuşağı (`Surum::V1` / `Surum::V2`) verir, `nihaiUstveri()` 1.x'te tarih ve sayıyı üstveriden, imza bilgilerini "Belge İmza" bileşeninden derler, `hedefler()` "Belge Hedef" bileşenindeki alıcıları döndürür.

Şifreli ve güncelleme paketlerinde `DesteklenmeyenPaketException`, paket olmayan dosyada `GecersizPaketException` fırlatılır.

### Doğrulama (üç ayrı katman)

```php
$rapor = $paket->dogrula();            // 1. YAPISAL
$rapor->gecerli();                     // hata yoksa true
foreach ($rapor->hatalar() as $bulgu) {
    echo $bulgu;                       // "[K.33] ..."
}

$profil = $paket->profilDenetle();     // 2. SIKI MOD (yalnız EYP 2.x)
$sonuc = $paket->imzalariDenetle($denetleyici);   // 3. ZİNCİR / İPTAL / ZAMAN DAMGASI
```

1. **`dogrula()` yapısaldır:** zorunlu bileşenler ve konumları, ilişkiler, üstveri ile ek tutarlılığı, `Core` uyumu, Id biçimleri, paket özeti ve nihai özetteki her özet değerinin içerikle eşleşmesi, imza ve mührün varlığı. İmza için yalnız imzalanan bileşenin imza bloğunda geçip geçmediğine bakılır. **Başarı imzanın geçerli, nitelikli ya da hukuken geçerli olduğu anlamına gelmez.**
2. **`profilDenetle()`** EYP 2.x'te imzanın Paket Özeti'ni, mührün Nihai Özet'i bayt bayt imzaladığını, P4 politikasını, SHA-2'yi, signingCertificateV2 ve signingTime'ı, imzada en az X Long, mührde A profilini arar. Ulaşılamayan profil açıkça hata yazılır; düşük profil yüksekmiş gibi sunulmaz. 1.x paketlerde uygulanmaz, o kuşağın gevşek kuralları korunur (tek özet yeter, SHA-1 dahil, nihai özet ve mühür zorunlu değil). Zincir ve iptal bu katmanın dışındadır.
3. **`imzalariDenetle()`** imza ve mührün sertifikalarını zincir, iptal ve zaman damgası açısından sınar (aşağıda).

### Zaman damgası ve sertifika denetimi

```php
use BahriCanli\EYazisma\Cades\Cades;
use BahriCanli\EYazisma\Denetim\SertifikaDenetimPolitikasi;
use BahriCanli\EYazisma\Denetim\SertifikaDenetleyici;
use BahriCanli\EYazisma\ZamanDamgasi\Rfc3161;

// TÜRKTRUST: HTTP Basic. Kamu SM: 'kamusm' (kullanıcı müşteri numarasıdır).
$zds = new Rfc3161('http://timestamp.turktrust.com.tr', $kullanici, $parola, 'basic');
$imza = Cades::zamanDamgasiEkle($imza, $zds);       // her imzacıya CAdES-T damgası

$denetleyici = SertifikaDenetleyici::dizinden('/yol/kok-sertifikalar', politika: new SertifikaDenetimPolitikasi);
$sonuc = $paket->imzalariDenetle($denetleyici);     // ['imza' => [...], 'muhur' => [...]]

foreach ($sonuc['imza'] as $imzaci) {
    $imzaci->sertifikaDenetimi->sonuc();     // 'gecerli' | 'gecersiz' | 'belirsiz'
    $imzaci->sertifikaDenetimi->ozet();      // "Sertifika geçerli; OCSP ile ..."
    $imzaci->damga?->zaman;                  // imza zaman damgası
}
```

Sonuç üç değerlidir ve eksik kanıt hiçbir zaman `gecerli` olmaz: iptal sunucusuna ulaşılamaması, ara sertifika iptalinin kanıtlanamaması, delta/dolaylı CRL ya da değerlendirilemeyen kritik uzantı `belirsiz` verir. Kesin olumsuzlar `gecersiz`dir: iptal, süre, tanınmayan kök, CA olmayan ara sertifika, `pathLenConstraint` aşımı, yanlış `keyUsage`/EKU, tanınmayan kritik uzantı, zayıf imza algoritması. İptal denetimi önce OCSP'yi dener (CertID, `thisUpdate`/`nextUpdate` denetlenir), ulaşılamazsa ya da "unknown" derse CRL'e bakar; yaprak ve her ara sertifika için yapılır (güven çıpası hariç). `new SertifikaDenetimPolitikasi(araIptalZorunlu: false)` ile gevşetilir. İmza anı, imzanın zaman damgası varsa damganın zamanıdır; imzadan sonra iptal edilen sertifikanın imzası geçerli sayılır.

`AkisHttpIstemci` OCSP/CRL/CA adreslerini (belgenin içinden geldikleri için) güvenilmez girdi sayar: yalnız http/https; genel olmayan adresler (loopback, özel, link-local/metadata, CGNAT) reddedilir; bağlantı çözülen adrese kurulur; en çok 3 yönlendirme her adımda yeniden denetlenir; yanıt 5 MiB ve süre 15 sn ile sınırlıdır. Kapalı ağdaki TSA/OCSP için `new AkisHttpIstemci(ozelAdreslereIzin: true)` bilerek verilmelidir. İstemci `Contracts\HttpIstemci` ile değiştirilebilir.

## Laravel

Servis sağlayıcı kendiliğinden keşfedilir. Yapılandırmayı yayımlamak için:

```bash
php artisan vendor:publish --tag=eyazisma-config
```

```dotenv
EYAZISMA_OLUSTURAN_TUR=tuzel
EYAZISMA_OLUSTURAN_KIMLIK=0123456789012345
EYAZISMA_OLUSTURAN_AD="Örnek Derneği"
EYAZISMA_DOGRULAMA_ADRESI=https://ornek.org.tr/belge-dogrula
```

Denetim ayarları (`eyazisma.denetim`, eski anahtarlar değişmedi): `EYAZISMA_KOK_DIZINI` güvenilir kök dizini, `EYAZISMA_ARA_IPTAL_ZORUNLU`, `EYAZISMA_ZAYIF_IMZA_IZINLI`, `EYAZISMA_HTTP_ZAMAN_ASIMI`, `EYAZISMA_HTTP_AZAMI_BOYUT`, `EYAZISMA_HTTP_OZEL_ADRESLERE_IZIN`. `EYazisma::sertifikaDenetleyici()` bunlarla kurulmuş denetleyici döndürür; kök dizini verilmezse hiçbir zincir güvenilir sayılmaz.

`EYazisma::yeni()` oluşturan, doğrulama adresi, dil, sürüm ve özet algoritmaları yapılandırmadan doldurulmuş bir paket oluşturucu döndürür:

```php
use BahriCanli\EYazisma\Laravel\Facades\EYazisma;

$paket = EYazisma::yeni()->konu('...')->dagitim(...)->ustYazi(...)->olustur();
$gelen = EYazisma::ac($yol);
```

## Bilinen sınırlar

- Paket bütünüyle bellekte işlenir; ZIP64 desteklenmez (4 GB sınırı). Okumada açılmış toplam boyut varsayılan olarak 256 MB ile sınırlıdır (`Paket::ac($yol, $boyutSiniri)`).
- `Core` bileşenine sürüm olarak `2.0` yazılır; `->surum('2.1')` ile değiştirilebilir.
- 1.x üretiminde 1.3'e özgü `TCYK` alanı ve 1.x mührü üretimi sınanmadı; 1.x okuma, eski İmzager'ın ürettiği gerçek paketlerle denendi.
- Zaman damgası sahte bir ZDS ile sınandı; TÜRKTRUST ve Kamu SM sunucularıyla canlı denenmedi. Kamu SM'nin `identity` başlığı yayımlanmış bir belgeye değil, istemcisinin davranışına göre yazıldı.
- Delta CRL, dolaylı ve kısmi CRL, `nameConstraints`, `policyMappings`, `policyConstraints`, `inhibitAnyPolicy` desteklenmez; bunlar `belirsiz` raporlanır.
- ATSv3/ATSHashIndex üretilmez ve doğrulanmaz. Arşiv damgasının sunucu sertifikası için iptal verisi eklenmez; `yenile: true` bunu telafi etmez. `escTimeStamp` (CAdES-X) üretilmez; P4 bunu istemez.
- X Long üretimi iptal kanıtını damgadan eski saymaz (`eskiKanitaIzin: true` ile gevşetilir). Bu bir standart maddesi değil, kütüphanenin temkinli tercihidir; CRL ile iptal veren zincirlerde gerekebilir.
- Profil tespiti ve ATSv2 kuralı iki gerçek EYP 2.x paketiyle doğrulandı; EU DSS, Kamu SM ya da resmî EYP araçlarıyla çapraz doğrulama yapılmadı (yayın öncesi açık iş).
- P4 politika özeti kütüphaneye gömülü değildir; resmî belgeden alınıp `ImzaPolitikasi`ye verilmelidir.
- Mobil imza operatörü/MSSP entegrasyonu yoktur; `HariciImzalayici` ve serileştirilebilir `CadesHazirlik` bunun için hazırlıktır.
- PDF imzalama/doğrulama kapsam dışıdır; üst yazı PDF'indeki imza bu kütüphane tarafından denetlenmez.
- Resmî XSD şemalarıyla çalışma anında doğrulama yapılmaz: şemalar libxml ile yüklenemiyor ve resmî API'nin ürettiği paketler de şemadan birebir geçmiyor. Üretilen XML geliştirme sırasında şemalara karşı denetlenmiştir.

## Test

```bash
composer install
vendor/bin/phpunit
```

Gerçek bir EYP 2.x paketiyle opt-in testler: `EYP_ORNEK_DOSYASI=/yol/paket.eyp` (sıkı mod) ve `EYP_ORNEK_DIZINI=/yol/acilmis-paket` (profil tespiti). Bu dosyalar depoya eklenmez. Gerçek zaman damgası sunucusuna karşı opt-in test: `EYP_TSA_URL`, `EYP_TSA_KIMLIK` (`basic`/`kamusm`/`yok`), `EYP_TSA_KULLANICI`, `EYP_TSA_PAROLA`; sunucu zincirini de denetlemek için `EYP_KOK_DIZINI`. Kimlik bilgileri yalnız ortam değişkeninden okunur, depoya ya da loga yazılmaz.

## Kaynaklar

- [e-Yazışma Teknik Rehberi ve yardımcı dokümanlar](https://www.tccb.gov.tr/resmiyazisma/eyp/dokumanlar/)
- [Resmî Java ve .NET API'leri](https://www.tccb.gov.tr/resmiyazisma/eyp/ciktilar/)
- [Kamu SM e-Yazışma Paketi sayfası](https://yazilim.kamusm.gov.tr/eit-wiki/doku.php?id=e-yazisma_paketi)

## Lisans

MIT
