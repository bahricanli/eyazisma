# CAdES standart analizi (v0.4.0)

Bu belge v0.4.0 için uygulanacak CAdES profillerinin normatif kaynaklarını, doğrulanmış gereksinimlerini ve
**açık engellerini** kaydeder. Durum sütunları şunlardır:

- **Doğrulandı:** kaynak metin okundu, satır/madde belirtildi.
- **Bekliyor:** kaynak henüz okunmadı; değer bilinen standarttan geliyor ama uygulamadan önce kaynakta doğrulanmalı.
- **Engel:** kaynak bulunamadı ya da çelişki var; uygulama yapılmaz.

Hiçbir değer tahmin edilerek tamamlanmamıştır.

## 1. Kaynaklar ve sürümler

| Kaynak | Sürüm | Adres | Durum |
|---|---|---|---|
| e-Yazışma Teknik Rehberi | v2.1 (10.06.2024); v2.0 (28.08.2020); v1.3 (26.02.2016) | https://www.resmiyazisma.gov.tr/media/dosya/eyazisma/dokumanlar/e-yazismateknikrehberi2-1.pdf (v2.0: `e-Yazisma_TeknikRehberiv2_0.pdf`, v1.3: `e-Yazisma_Teknik_Rehberi_v1-3.pdf`, aynı klasörde) | **v2.1 Doğrulandı** (metne çevrilip okundu, bkz. 2.1); v2.0 ve v1.3 okunmadı |
| Elektronik İmza Kullanım Profilleri Rehberi (P1–P4) | Sürüm 1.0, 1 Ekim 2011 | https://kamusm.bilgem.tubitak.gov.tr/dosyalar/mevzuat/kurul_kararlari/elektronik-imza-kullanim-profilleri-rehberi.pdf | **Doğrulandı** (metne çevrilip okundu) |
| P2, P3, P4 imza politikaları (rehber PDF'inin içinde) | Sürüm 1.0, geçerlilik başlangıcı 02.07.2012 (Kurul Kararı 2012/DK-15/299) | aynı PDF; resmî kopya: `http://www.eimza.gov.tr/EimzaPolitikalari/216792161015070331.pdf` (P4) | OID **doğrulandı**, özet değeri **engel** (bkz. 4) |
| ETSI TS 101 733 (CAdES) | V1.8.1 (politikanın atfı; metni okunmadı); V2.2.1 (2013-04) okundu | https://www.etsi.org/deliver/etsi_ts/101700_101799/101733/ | **V2.2.1 kısmen Doğrulandı** (§4.4.4, §6.4); V1.8.1 **Bekliyor** |
| ETSI EN 319 122-1 | V1.3.1 (2023-06) | https://www.etsi.org/deliver/etsi_en/319100_319199/31912201/01.03.01_60/en_31912201v010301p.pdf | **Kısmen Doğrulandı** (§5.5 arşiv damgası); EN 319 122-2 **Bekliyor** |
| BTK Elektronik İmza ile İlgili Süreçlere ve Teknik Kriterlere İlişkin Tebliğ | RG 4/10/2025-33037 değişikliğine kadar | https://www.mevzuat.gov.tr/mevzuat?MevzuatNo=8716&MevzuatTur=9&MevzuatTertip=5 | **Madde 6 Doğrulandı**; tamamı okunmadı |
| RFC 5126 (CAdES, tarihsel) | Şubat 2008 | https://www.rfc-editor.org/rfc/rfc5126 | **Kısmen Doğrulandı** (§4.4.4, §6.3.5–6.4.1) |
| RFC 5652 (CMS), RFC 5035 (ESSCertIDv2), RFC 3161 / 5816 (TSP), RFC 5280 (PKIX/CRL), RFC 6960 (OCSP) | — | https://www.rfc-editor.org/ | **Bekliyor** |

## 2. P4 profili: doğrulanmış gereksinimler

Kaynak: Profiller Rehberi, Tablo 1 ve §8.4; P4 politikası §4.1.2, §4.2.1.2–§4.2.1.5, §4.2.3.2, §4.2.4.

- **P4 = "ES-XL", ÇİSDuP kontrollü, kesinleşme süresi uygulanmaz.** Rehberdeki dipnot ES-XL'i "CAdES-XL" ile eşler.
- **Politika OID'i:** `2.16.792.1.61.0.1.5070.3.3.1` (Politika-3, SürümNo-1). P2: `...3.1.1`, P3: `...3.2.1`.
- **İmzalı nitelikler (zorunlu):** contentType, messageDigest, signingCertificateV2, signingTime, sigPolicyId.
- **İmzasız nitelikler (zorunlu):** signatureTimeStampToken, certificateRefs, revocationRefs, certValues, revocationValues.
  `escTimeStamp` / `certCRLTimestamp` P4 listesinde **yok**. Rehberin dipnotu ES-XL'i yalnızca "CAdES-XL" ile eşler.
  Yani P4, `escTimeStamp` (Type 1) ya da `certCRLTimestamp` (Type 2) içermeyen, düz "CAdES-XL"dir. **Düzeltme:** bu
  belgenin ilk sürümü ve sohbetteki özet bunu "X Long Type 1" diye adlandırmıştı; yanlıştı, Type 1 `escTimeStamp`'in
  varlığıyla tanımlanır. Profil tespiti P4'ü `escTimeStamp` aramadan tanımalıdır.
- **Sertifika:** imzacının sertifikası SignedData `certificates` alanında bulunmalı; ara sertifikaların bulunması zorunlu değil.
- **İptal:** imza sertifikası için ÇİSDuP (OCSP) zorunlu; zincirdeki ESHS sertifikaları için SİL ya da ÇİSDuP.
- **Zaman damgası:** signingTime'dan en geç 2 saat sonra alınmalı. Doğrulama sırasında sertifika geçerliliği damga
  zamanına göre değerlendirilir; damga anında süresi dolmuş ya da iptalli sertifika imzayı geçersiz kılar.
- **Ayrık/bitişik:** politika ikisine de izin verir; EYP için tümleşik zorunlu (bkz. 2.1).
- Doğrulayan taraf eksik imzasız nitelikleri tamamlamak zorundadır (§4.2.2.1). Bu, profil yükseltmenin standartla örtüşen yönüdür.

### 2.1 EYP Teknik Rehberi v2.1'in CAdES maddeleri

Kaynak: Teknik Rehber v2.1, §6.2.1.4–§6.2.1.8 (dipnotlar 1–3) ve "Paket Özeti"/"Nihai Özet" bölümleri.

- **Elektronik İmza:** "Paket Özeti"nin imzalanmasıyla oluşan **CAdES tümleşik imza**, **P4 (CAdES-X Long)**.
  Pakette tam bir tane bulunur. **Seri ve paralel imzalama** bu bileşende kullanılabilir.
- **Paraf Elektronik İmza** (isteğe bağlı, en fazla bir): "Paraf Özeti"nin imzası, aynı biçimde P4 CAdES-X Long tümleşik imza.
  Seri ve paralel imzalama kullanılabilir.
- **Elektronik Mühür:** "Nihai Özet"in kurum mühür sertifikasıyla imzası, CAdES tümleşik imza, **P4 (CAdES-A)**;
  belge saklandığı sürece **arşiv imzası yenilenir**. Mühürde seri ve paralel imzalama **kullanılamaz**. Pakette tam bir
  tane bulunur ve 2.0'dan beri zorunludur.
- **İstisna:** TSK, Jandarma, Sahil Güvenlik, MİT, Emniyet ve Dışişleri için (23/10/2010 tarihli 27738 sayılı Resmî
  Gazete yönetmeliği) imza ve mühürde **P3** kullanılabilir. Yani README'deki "P4" varsayılandır; "Hakkında" sayfasındaki
  "P3" bu istisnayı anlatıyor.
- Dipnot: Profiller Rehberi'nin **en güncel hâline uyum zorunlu**; rehber son olarak 02.07.2012 tarihli 2012/DK-15/299
  sayılı Kurul Kararı ile yayımlanmış.
- **Özet algoritmaları:** BTK'nın "Elektronik İmza ile İlgili Süreçlere ve Teknik Kriterlere İlişkin Tebliğ"inde
  tanımlılarla sınırlı. 2.0'dan beri SHA-1 ve RIPEMD-160 yok; Paraf Özeti, Paket Özeti ve Nihai Özet'te her bileşen için
  **iki farklı algoritmayla iki özet** gerekir ve biri SHA-512 olmalıdır. İmza algoritmalarının (RSA/ECDSA) listesi bu
  rehberde değil, Tebliğ'de; **Tebliğ okunmadı** (bkz. engel 5).

### 2.2 CAdES-A: ETSI gereksinimleri ve izinli algoritmalar

Kaynak: TS 101 733 V2.2.1 §4.4.4, §6.4.1; EN 319 122-1 V1.3.1 §5.5.2, §5.5.3; RFC 5126 §6.4.1; Tebliğ Madde 6.

**Ne olduğu.** CAdES-A, imzaya bir ya da daha fazla **arşiv zaman damgası** (imzasız nitelik) eklemektir. TS 101 733
V2.2.1 iki biçim tanımlar: **ATSv2** (X Long üzerine) ve **ATSv3** (herhangi bir seviyenin üzerine). Aynı belge,
standarda uygunluk iddia eden sistemlerin **ATSv3 üretmesi** gerektiğini, ATSv2'nin geriye dönük uyumluluk için
kaldığını söyler (§4.4.4). EN 319 122-1 yalnız ATSv3'ü tanımlar (baseline LTA).

**ATSv2** (`1.2.840.113549.1.9.16.2.48`): damga özeti şu birleştirmenin özetidir (tag ve uzunluk dahil, saklanan
kodlamayla): `encapContentInfo` + (içerik ayrıksa dış içerik) + SignedData `certificates` ve `crls` + SignerInfo'nun
**tüm** alanları (imzalı ve imzasız nitelikler dahil). Doğrularken **sonraki** arşiv damgaları dışarıda bırakılır.
İlk damgadan önce `certValues` ve `revocationValues` bulunmalıdır. `signatureValue` için ayrı madde yok; "SignerInfo'nun
tüm veri öğeleri"ne dahil olduğu **yorumdur**, EU DSS ile sınanacak.

**ATSv3** (`0.4.0.1733.2.4`): özet girdisi, sırayla ve ham kodlamayla (tag+uzunluk+değer): (1) `eContentType`;
(2) imzalanan verinin özeti (messageDigest hesabındaki içerikle aynı, damga özetiyle aynı algoritma); (3) ilgili
SignerInfo'nun `version`, `sid`, `digestAlgorithm`, `signedAttrs`, `signatureAlgorithm`, `signature` alanları sırasıyla;
(4) tek bir `ATSHashIndexV3` (`hashIndAlgorithm`, `certificatesHashIndex`, `crlsHashIndex`,
`unsignedAttrValuesHashIndex`; her biri ayrı öğe özetlerinin dizisi). Bu `ats-hash-index-v3` (`0.4.0.19122.1.5`),
damga belirtecinin **kendi** imzasının imzasız niteliği olarak belirtece eklenir. Böylece sonradan karşı imza, yeni
sertifika ya da yeni damga eklemek önceki damgayı bozmaz.

**Yenileme.** Her ikisinde de damgalar birikir; önceki damgalar korunur. ATSv3 eklemeden önce eksik doğrulama verisi
SignedData'ya eklenir. Zaten ATSv2/LTV varsa SignedData `certificates`/`crls` **değiştirilmez**; yeni veri en son arşiv
damgasının belirtecine (TSU SignedData'sı ya da belirtece eklenen `certValues`/`revocationValues`) konur. Delta CRL
varsa tam CRL kümesi eklenir. Yeni damga, öncekinden **daha güçlü algoritma** kullanmalıdır (TS 101 733 §6.4.1).

**ATSHashIndex'in iki sürümü var; ikisi de farklı.** Doğrulayıcı ikisini de okuyabilmelidir:

| | TS 101 733 V2.2.1 §6.4.2 `ats-hash-index` | EN 319 122-1 V1.3.1 §5.5.2 `ats-hash-index-v3` |
|---|---|---|
| OID | `0.4.0.1733.2.5` | `0.4.0.19122.1.5` |
| `hashIndAlgorithm` | `DEFAULT sha256` (kodlamada belirsizlik doğurur) | zorunlu, DEFAULT yok |
| unsigned alan adı | `unsignedAttrsHashIndex`: her **Attribute** için bir özet | `unsignedAttrValuesHashIndex`: her **AttributeValue** için ayrı özet (`attrType ‖ değer`) |
| durum | EN 319 122-1 A.2.6: **kullanımdan kaldırıldı** | güncel |

Her iki belgede de ATSv3'ün kendisi aynı OID'dir (`0.4.0.1733.2.4`) ve aynı dört parçalı özet girdisini kullanır; fark
yalnızca dizinin biçimindedir. EN 319 122-1 A.2.4–A.2.5: **ATSv2 ve long-term-validation kullanımdan kaldırıldı; yeni
ATSv2 üretilmemeli**, ömür ATSv3 ile uzatılmalıdır. Yani: ATSv2 yalnız **okunur ve doğrulanır**; yeni üretimde ATSv3
(`ats-hash-index-v3`) seçilir. EYP'nin ATSv2 beklemesi ihtimali engel 4'te açık kalır.

**Standardın kendi tutarsızlığı.** EN 319 122-1 §5.5.3 metni, ATSv3'ün "id-aa-signatureTimeStampToken OID ile
tanımlanacağını" yazıyor, hemen altındaki tanım ise `0.4.0.1733.2.4` veriyor. Büyük olasılıkla yazım hatasıdır; EU DSS
çıktısıyla doğrulanacak, doğrulanana kadar `0.4.0.1733.2.4` kullanılır.

**Hâlâ açık.** `signedAttrs`'ın özet girdisine `[0] IMPLICIT` etiketiyle mi SET etiketiyle mi girdiği (standart "ham
kodlamasıyla, sırasıyla" diyor; SignerInfo'daki saklanan biçim `[0]`). EU DSS ve bir ETSI test vektörüyle sınanacak.

**İzinli algoritmalar** (BTK "Elektronik İmza ile İlgili Süreçlere ve Teknik Kriterlere İlişkin Tebliğ", Madde 6, RG
4/10/2025-33037 değişikliğine kadar): imza sahibi için RSA ≥ 2048 bit, DSA ≥ 3072 bit ya da eliptik eğri ≥ 256 bit;
ESHS'nin imzalamalarında RSA ancak **RSA-PSS** ile ve ≥ 4096 bit; özet: **SHA2-256/384/512, SHA3-256/384/512**.
SHA-1 listede yok. **Bu parametreler 31/12/2027'ye kadar geçerli.** Tebliğ ESHS işleyişini düzenler; Teknik Rehber özet
algoritmaları için Tebliğ'e atıf yaptığından kütüphane bu listeyi **imza üretiminde izinli küme** olarak kullanır.
Tebliğ'in kapsamı tam olarak EYP istemcisi için bağlayıcı olmayabilir; bu, kullanıcı kararı gerektirir.

## 3. Nitelik OID'leri

Politikanın kendi Tablo 1/2'sinde doğrulananlar işaretlidir; diğerleri ETSI/RFC kaynağından doğrulanacak.

| Nitelik | OID | Durum |
|---|---|---|
| contentType | 1.2.840.113549.1.9.3 | Doğrulandı |
| messageDigest | 1.2.840.113549.1.9.4 | Doğrulandı |
| signingTime | 1.2.840.113549.1.9.5 | Doğrulandı |
| sigPolicyId (signaturePolicyIdentifier) | 1.2.840.113549.1.9.16.2.15 | Doğrulandı |
| signingCertificateV2 | 1.2.840.113549.1.9.16.2.47 | Doğrulandı |
| signatureTimeStampToken | 1.2.840.113549.1.9.16.2.14 | Doğrulandı (kodda var) |
| certificateRefs | 1.2.840.113549.1.9.16.2.21 | Doğrulandı |
| revocationRefs | 1.2.840.113549.1.9.16.2.22 | Doğrulandı |
| certValues | 1.2.840.113549.1.9.16.2.23 | Doğrulandı |
| revocationValues | 1.2.840.113549.1.9.16.2.24 | Doğrulandı |
| escTimeStamp (X Type 1) | 1.2.840.113549.1.9.16.2.25 | Doğrulandı (RFC 5126 §6.3.5) |
| certCRLTimestamp (X Type 2) | 1.2.840.113549.1.9.16.2.26 | Doğrulandı (RFC 5126 §6.3.6) |
| archiveTimeStampV2 (ATSv2) | 1.2.840.113549.1.9.16.2.48 | Doğrulandı (TS 101 733 V2.2.1 §6.4.1) |
| archiveTimeStampV3 (ATSv3) | 0.4.0.1733.2.4 | Doğrulandı (EN 319 122-1 V1.3.1 §5.5.3) |
| ats-hash-index-v3 | 0.4.0.19122.1.5 | Doğrulandı (EN 319 122-1 V1.3.1 §5.5.2) |
| eski archiveTimestamp (v1, kullanımı önerilmez) | 1.2.840.113549.1.9.16.2.27 | Doğrulandı (TS 101 733 §6.4.1 NOTE 1); uygulanmayacak |

## 4. Engeller (uygulamayı durduran eksikler)

> **Güncelleme (§8):** gerçek bir EYP paketi incelendi. Engel 1 (politika özeti) gözlemle, engel 4 (mühür ATSv2/ATSv3) ve engel 8 (örnek yok) ATSv2 için çözüldü; ATSv3 ve resmî doğrulama hâlâ açık.

1. **Politika özet değeri alınamadı.** EPES için `SignaturePolicyId.sigPolicyHash` gerekir. Rehber PDF'i özeti içermiyor;
   değer `CMS_216792161015070331.xml` ya da `PDF_SHA256_216792161015070331.hash` dosyalarındaydı. Bu dosyaların
   yayımlandığı `www.eimza.gov.tr` alan adı artık çözümlenmiyor; `kamusm.bilgem.tubitak.gov.tr` ve `www.btk.gov.tr`
   altındaki aynı yollar 404 veriyor. Özet uydurulmayacak. P4 EPES üretimi, politika özetini **çağıranın verdiği** ve
   biçimi doğrulanan bir değer olarak tasarlanacak; resmî özet bulunana kadar varsayılan olarak gömülmeyecek.
   Elde edilmesi gereken: BTK/Kamu SM'den güncel politika dosyaları.
2. ~~Teknik Rehber v2.1 okunmadı.~~ **Çözüldü**, bkz. 2.1.
3. ~~Profil adı çelişkisi.~~ **Çözüldü:** varsayılan P4; P3 yalnız yönetmelikte sayılan kurumlar için istisna. Kütüphane
   profili çağıranın seçeceği bir parametre olarak sunacak, varsayılan P4.
4. **CAdES-A'nın EYP'deki varyantı belirsiz (kısmen çözüldü, bkz. 2.2).** ETSI hash girdileri okundu. Açık kalanlar:
   EYP doğrulayıcılarının ATSv2 mi ATSv3 mü beklediği; mühürde hangi politika OID'inin kullanılacağı (P4 politikası X Long
   için yazılmış, arşiv niteliği listelemiyor). Karar için resmî EYP Java/.NET API v2.1 çıktısıyla karşılaştırma gerekir.
   Çözülene kadar CAdES-A **varsayılan olarak üretilmez**; ATSv3 ETSI uyumlu biçimde yazılırsa deneysel ve işaretli olur.
5. ~~ETSI metinleri ve BTK Tebliği okunmadı.~~ **Büyük ölçüde çözüldü:** TS 101 733 V2.2.1 (§4.4.4, §6.4), EN 319 122-1
   V1.3.1 (§5.5) ve Tebliğ Madde 6 okundu. X Long Type 1'in `escTimeStamp` hash girdisi P4 için gerekmediğinden okunmadı;
   X Long için `certificateRefs` / `revocationRefs` kodlaması (TS 101 733 §6.2) uygulamadan önce okunacak.
6. **Gerçek EYP örnekleri ve resmî araçlar.** Sitede Java ve .NET API'leri (v2.1) ile test platformu
   (https://testeyazisma.tccb.gov.tr/) var. Karşılıklı doğrulama için kullanılacak; çalışma zamanı bağımlılığı değil.
   Erişim yoksa bu bir yayın engeli olarak kalır.

7. **Kamu SM wiki sayfaları okunamadı.** `yazilim.kamusm.gov.tr/eit-wiki/...p4_cades-a` ve
   `.../esya-api/...esya:eimza:tipler` ürün dizinine (`kamusm.bilgem.tubitak.gov.tr/urunler/yazilim/`) yönleniyor; içerik
   alınamadı. MA3 API PDF'i yalnız "ES-XL" ve "ES-A" imza düzeylerini sayıyor, ATS sürümü ya da politika yazmıyor. Kamu SM
   P4 CAdES-A'nın hangi ATS sürümünü kullandığı **doğrulanamadı**. Yol: EYP Java/.NET API v2.1 örnek mührü ya da Kamu
   SM'den belge. Bu ikili dosyalar (zip) kullanıcı onayı olmadan indirilmez.
8. **Gerçek ATSv2/ATSv3 örneği yok.** Özet girdisi okumaları (imzaya `signatureValue`'nun dahil olması, ATSv3'te
   `signedAttrs` etiketi) gerçek örnekle ya da EU DSS ile doğrulanana kadar doğrulayıcı uyuşmazlığı `geçersiz` değil
   `belirsiz` raporlar.

## 5. Mevcut kod incelemesi (v0.3.1)

`Der` ve `Cades` aşağıdaki sınırlarla çalışıyor; WP1 öncesinde ele alınacak:

| Bulgu | Yer | Etki |
|---|---|---|
| `Der::kume()` kopyaları siler (`array_unique`) ve öğeleri yeniden sıralar. Tam bir DER TLV başka bir TLV'nin kendisi olmayan öneki olamaz; bu yüzden düz bayt sıralaması DER "SET OF" sıralamasıyla aynı sonucu verir (önceki "önek" iddiası geri alındı). | `src/Cades/Der.php:135` | Asıl tehlike sıralama değil, **yeniden kurma**: `Cades::kur()` sertifika, CRL, imzacı ve imzasız nitelikleri kopyasız ve yeniden sıralı yazar. Kanonik olmayan bir üreticinin imzasında ya da ATS taşıyan imzada bu, damganın kapsadığı baytları değiştirir. Dokunulmayan öğeler ham kalmalı; ATS varsa kök `certificates`/`crls` değiştirilmemeli; `birlestir` arşiv damgalı imzayı reddetmeli. Yapılacak: `yapisi` + `kur` bayt-özdeşlik testi. |
| `Der::oge()` en kısa uzunluk biçimini zorlamıyor (ör. `81 05`). | `src/Cades/Der.php:167` | Okuma toleransı; sıkı doğrulama modunda reddedilmeli. |
| Uzunluk üst sınırı yok (4 bayt, ~4 GB); iç içe derinlik sınırı yok. | `src/Cades/Der.php:170` | Kaynak sınırı; kötü niyetli girdide bellek tüketimi. |
| `Cades::ac()` `OPENSSL_CMS_NOVERIFY` ile doğruluyor; imzacının sertifikasıyla signingCertificateV2 eşleşmesine bakmıyor. | `src/Cades/Cades.php:61` | "Matematik doğru" ile "profil uygun" ayrımı; sıkı API'de ayrıca denetlenecek. |
| `Cades::imzacilar()` yalnız içerik eşleşmesine bakıyor; içerik `!==` ile karşılaştırılıyor. | `src/Cades/Cades.php:37` | Ayrık imza desteklenmiyor (tümleşik EYP için yeterli). |
| `zamanDamgasiEkle()` imza değeri üzerinden damga alıyor; damga token'ını (imprint, nonce, TSA sertifikası, EKU) doğrulamıyor. | `src/Cades/Cades.php:124` | WP3 T profili tespitinde doğrulama eklenecek. |
| Denetim yalnız yaprak sertifikayı iptal kontrolüne sokuyor; delta ve dolaylı CRL yok. | `src/Denetim/` | README'de belgelenmiş; WP4. |

## 6. Uygulama sırası (bu analize göre)

1. **WP1/WP2'ye başlanabilir:** BES üretimi, signedAttrs (contentType, messageDigest, signingCertificateV2, signingTime),
   RSA PKCS#1 v1.5 / RSA-PSS / ECDSA, harici imzalama. Hiçbiri engelli maddeye bağlı değil.
2. **EPES (sigPolicyId):** politika özeti gelene kadar yalnız çağıranın verdiği, doğrulanmış özetle çalışır.
3. **T ve X Long (Type 1):** nitelik OID'leri doğrulandı; kesin hash girdileri ETSI TS 101 733 V1.8.1 okunduktan sonra.
4. **A:** engel 4 ve 5 çözülene kadar yapılmaz; desteklenmeyen olarak belgelenir. Mühür için bu, yayın kabul
   kriterini etkiler ("BES/EPES/T/X Long/A üretimi"); kullanıcı kararı gerekir.

Test karşılığı (planlanan): her nitelik için bağımsız doğrulayıcıda (OpenSSL CMS, EU DSS) pozitif/negatif test;
politika OID'i için `tests/Unit/` altında sabit-değer testi.

## 7. WP3 uygulama durumu (profil tespiti ve yükseltme)

Kaynak: ETSI TS 101 733 V2.2.1 §6.2–6.3 ve Ek A.1 (X.208 modülü, `EXPLICIT TAGS`, A.2'ye göre önceliklidir).

| Profil | Tespit | Yükseltme | Not |
|---|---|---|---|
| BES / EPES | Doğrulanır (imza matematiği, zorunlu imzalı nitelikler, politika niteliği) | Üretimde (WP1) | Politika özeti gerçek belgeyle karşılaştırılmaz (resmî özet yok, engel 1). |
| T | Doğrulanır (damga CMS imzası, özet = hash(imza değeri), TSA `timeStamping` EKU) | `CadesProfilYukseltici::tyeYukselt()` | TSA zincir güveni ve iptali burada denetlenmez. Nonce `Rfc3161` sağlayıcısında denetlenir. |
| C | Doğrulanır: certificateRefs özetleri gerçek sertifikalarla, revocationRefs özetleri revocationValues ile eşleşir | Yok (iptal verisi toplama WP4'e bağlı) | Değerler yoksa durum `mevcut`, doğrulanmış sayılmaz. |
| X (escTimeStamp / certCRLTimestamp) | Yalnız varlık; `mevcut` | Yok | Özet girdisi RFC 5126 NOTE 2 yüzünden belirsiz. |
| X Long | certValues + revocationValues, başvurularla tutarlıysa `dogrulandi` | Yok | P4 böyledir: X damgası aranmaz. |
| A (ATSv2 / ATSv3) | Yalnız varlık; her zaman `mevcut` | Yok | Doğrulama kodu yok; engel 4 ve 8. Hiçbir koşulda `dogrulandi` verilmez. |

Ayrıştırma kuralları: iç içe `[0]`/`[1]` etiketleri EXPLICIT'tir (RevocationValues ve CrlOcspRef içinde bir SEQUENCE sarar).
`ImzaciProfili::ulasilan()` zinciri kopan yerde durur: geçersiz T, üstündeki profilleri sağlanmış saymaz.
Yükseltme imzalı nitelikleri ve imza değerini bayt düzeyinde korur; doğrulanmış T varken damga istemez; üst profil niteliği olup T olmayan yapıyı reddeder.

## 8. Gerçek bir EYP paketinden gözlemler

Kaynak: kullanıcının sağladığı, 2025-01 tarihli bir `.eyp` paketi (kurum EBYS'sinden; paket ve içeriği depoya **eklenmedi**, kişisel veri içerir). Testte `EYP_ORNEK_DIZINI` ortam değişkeniyle açılmış dizin verilirse kullanılır, yoksa test atlanır. Tek örnek olduğundan aşağıdakiler "gözlenmiş" bulgudur, resmî doğrulama değildir.

| Konu | Gözlem |
|---|---|
| Paket | `Imzalar/ImzaCades.imz`, `Muhur/MuhurCades.imz`, `PaketOzeti`, `ParafOzeti`, `NihaiOzet`, `NihaiUstveri`, `Ustveri`, `UstYazi`. |
| İmza profili | İmzalı: contentType, signingTime, messageDigest, sigPolicyId, signingCertificateV2. İmzasız: signatureTimeStampToken, certificateRefs, revocationRefs, certValues, revocationValues. escTimeStamp yok. Yani P4 düz CAdES-XL (§2 ile uyumlu). |
| Mühür profili | İmzayla aynı nitelikler ve ek olarak **tek `id-aa-ets-archiveTimestampV2` (`1.2.840.113549.1.9.16.2.48`)**. ATSv3 (`0.4.0.1733.2.4`) yok. EYP mührü bu örnekte ATSv2'dir. |
| Politika | İmza ve mühürde aynı: `2.16.792.1.61.0.1.5070.3.3.1` (P4), özet SHA-256 `ff39bd29463383f69b2052ac47439e06ce7c3b8646e888b6e5ae3e46ba08117a`, qualifier `id-spq-ets-uri` = `http://www.eimza.gov.tr/EimzaPolitikalari/216792161015070321.pdf`. Özet resmî belgeden değil örnekten gözlendi; kütüphane yine de varsayılan olarak gömmez. |
| ATSv2 özet girdisi | **Doğrulandı** (SHA-256 örnek damga özetiyle birebir): `encapContentInfo` (TLV) ‖ `certificates [0]` (TLV, saklandığı gibi) ‖ `crls` (yoksa boş) ‖ SignerInfo alanları sırayla (version, sid, digestAlgorithm, signedAttrs `[0]`, signatureAlgorithm, signature; **dış SEQUENCE başlığı yok, imza değeri dahil**) ‖ bu damgadan önceki imzasız niteliklerle yeniden kodlanmış `[1]` (etiket `0xA1`). Bu, §2.2'deki "imza değeri kapsanır mı" ve "hangi etiket" sorularını ATSv2 için kapatır. |
| Doğrulayıcı | `CadesProfilDenetleyici` bu örnekte imzayı `x-uzun`, mührü `a` olarak raporlar; her ikisinde T, C ve X Long kanıtla doğrulanır. |

Hâlâ açık: ATSv3 özet girdisinde `signedAttrs` etiketi; resmî doğrulayıcılarla çapraz doğrulama; TSA ve imzacı zincir güveni; politika özetinin resmî kaynağı.

## 9. WP4: zincir, güven ve iptal denetimi

Uygulanan (RFC 5280 alt kümesi, `SertifikaDenetleyici`):

| Kural | Davranış |
|---|---|
| Zincir | Güvenilir köke imza doğrulamasıyla bağlanır; ara sertifikalar imza bloğundan, verilenlerden ya da AIA `caIssuers` adresinden alınır. |
| basicConstraints | Ara sertifikalarda CA:TRUE zorunlu, `pathLenConstraint` denetlenir; yaprak CA ise reddedilir. |
| keyUsage | Ara sertifikalarda `keyCertSign`; yaprakta amaca göre `digitalSignature`/`nonRepudiation`. CRL yayıncısında `cRLSign`. |
| extendedKeyUsage | Zaman damgası amacında yaprakta `timeStamping`; ara sertifikada EKU varsa `anyEKU`/`timeStamping` dışı kısıt reddedilir. |
| Kritik uzantılar | Tanınmayan kritik uzantı: `gecersiz`. `nameConstraints`, `policyMappings`, `policyConstraints`, `inhibitAnyPolicy` kritikse değerlendirilemez: `belirsiz`. |
| Zayıf algoritma | MD2/MD5/SHA-1 imzalı sertifika, OCSP ve CRL reddedilir (`SertifikaDenetimPolitikasi::zayifImzaIzinli` ile gevşetilir). |
| İptal | Yaprak ve her ara sertifika (güven çıpası hariç) için OCSP, olmazsa CRL. Ara iptali kanıtlanamazsa `belirsiz`; politika `araIptalZorunlu: false` ile gevşetilebilir. |
| OCSP | `CertID` (hash algoritması, issuerNameHash, issuerKeyHash, seri) yayıncıyla eşleşmeli; `thisUpdate` gelecekte olamaz, `nextUpdate` geçmemeli (yoksa yaş sınırı); yetkili imzacının süresi geçerli olmalı. |
| CRL | Yayıncı adı eşleşmeli, `nextUpdate` zorunlu ve geçmemiş, imza geçerli. Delta CRL, dolaylı CRL (`certificateIssuer`), nedene göre bölünmüş ve nitelik-sertifikası CRL'leri desteklenmez: iptal durumu `bilinmiyor`, sonuç `belirsiz`. |
| Sonuç | `SertifikaDenetimi::sonuc()` = `gecerli` / `gecersiz` / `belirsiz`. Ağ hatası ve eksik kanıt hiçbir zaman `gecerli` olmaz. |

HTTP istemcisi (`AkisHttpIstemci`): yalnız http/https, kullanıcı bilgisi yok, ad çözülüp genel olmayan adresler (loopback, özel, bağlantı-yerel/metadata, CGNAT, IPv4-eşlenmiş/6to4/NAT64 gömülü adresler) reddedilir, bağlantı çözülen adrese kurulur (DNS yeniden bağlama), yönlendirmeler elle ve her adımda yeniden denetlenerek en çok 3 kez izlenir, https'ten http'ye düşülmez, yanıt boyutu (5 MiB) ve süre sınırlıdır. Özel ağdaki bir TSA/OCSP için `ozelAdreslereIzin: true` bilinçli verilmelidir.

Henüz yok: nameConstraints/policy işleme. Zaman damgası sunucusu sertifikasının zinciri artık `CadesProfilDenetleyici::incele($cades, $denetleyici)` ile denetlenebilir (amaç: zaman damgası, doğrulama zamanı: damga anı); denetleyici verilmezse bulgu "değerlendirilmedi" der.

## 10. WP5: EYP entegrasyonu

- `Paket::paketOzeti()` imzalanır (EYP dosyasının tamamı değil); `Paket::nihaiOzet()` mühürlenir. Mevcut `Imzalayici` sözleşmesi değişmedi; `CadesImzalayici` yeni CAdES üreticisini ona bağlar ve isteğe bağlı `ZamanDamgasiSaglayici` ile CAdES-T'ye yükseltir. X Long için bkz. §11; A üretimi yoktur; eksik profil `profilDenetle()` ile açıkça raporlanır.
- Denetim üç ayrı katmandır:
  1. `Paket::dogrula()`: YAPISAL (yapı, ilişkiler, üstveri, özet değerleri). Başarı imzanın geçerli olduğu anlamına gelmez.
  2. `Paket::profilDenetle()`: SIKI MOD, yalnız EYP 2.x. İmzalanan içerik bayt bayt Paket/Nihai Özet mi, P4 politikası, SHA-2, signingCertificateV2, signingTime, imza en az X Long, mühür A. EYP 1.x'te uygulanmaz.
  3. `Paket::imzalariDenetle(SertifikaDenetleyici)`: zincir, iptal, zaman damgası sunucusu (§9).
- Laravel: mevcut config anahtarları aynen duruyor; `eyazisma.denetim` bölümü ve `EYazismaManager::sertifikaDenetleyici()` eklendi.
- İki gerçek EYP 2.x örneği sıkı modu hatasız geçer (`EYP_ORNEK_DOSYASI` ile opt-in test).
- EYP 1.x örneği (BelgeImza.xml'li) gözlemi: `ImzaCades.imz` yalnız CAdES-BES (politika, zaman damgası yok); üst yazı PDF'i ayrıca PDF içinde (adbe.pkcs7.detached) imzalı olabilir. Bu PDF imzası kütüphanenin kapsamı dışındadır (PDF'i imzalamaz, doğrulamaz).

## 11. CAdES-C ve X Long üretimi (WP3)

`CadesProfilYukseltici::xUzunYukselt(cades, denetleyici, eskiKanitaIzin)`. Doğrulanmış T'si olan her imzacının imzasız niteliklerine dört nitelik eklenir (TS 101 733 V2.2.1 Ek A.1, EXPLICIT TAGS; kodlama iki gerçek EYP X Long örneğiyle birebir aynı biçimde):

| Nitelik | İçerik |
|---|---|
| `certificateRefs` (…2.21) | Her zincir üyesi (imzacı hariç, güven çıpası dahil) için `OtherCertID`: SHA-256 `OtherHash` + `IssuerSerial` (directoryName [4]). |
| `revocationRefs` (…2.22) | İmzacı ve her ara sertifika için bir `CrlOcspRef`. OCSP: `[1]` > `OcspListID` > `OcspResponsesID` { `ocspIdentifier` {ResponderID, producedAt}, `ocspRepHash` SHA-256 (BasicOCSPResponse üzerinden) }. CRL: `[0]` > `CRLListID` > `CrlValidatedID` { `crlHash` SHA-256, `crlIdentifier` {issuer, thisUpdate, crlNumber} }. |
| `certValues` (…2.23) | Başvurulan sertifikaların DER'i. |
| `revocationValues` (…2.24) | `[0]` CertificateList'ler, `[1]` BasicOCSPResponse'lar. |

Kurallar (kasıtlı olarak temkinli; standart maddesi değil, kütüphane tercihidir):
- Kanıt, `SertifikaDenetleyici::denetle()` çıktısındaki ham OCSP/CRL'dir; yani imzası, `CertID`'si ve süresi zaten denetlenmiştir. Sertifika zinciri `gecerli` değilse, ara iptali denetlenmemişse (`araIptalZorunlu: false`), sertifika iptal edilmişse X Long üretilmez (istisna).
- Kanıt zamanı (OCSP `producedAt`, CRL `thisUpdate`) imza zaman damgasından eskiyse reddedilir; CRL ile iptal veren zincirlerde CRL damgadan önce yayımlanmış olabileceğinden `eskiKanitaIzin: true` gerekebilir. Bu kuralın hangi standart maddesine dayandığı doğrulanmadı.
- `escTimeStamp` / `certCRLTimestamp` (CAdES-X) üretilmez; P4 bunu istemez (§2).
- İmzacıda C/X/A niteliklerinden biri kısmen varsa dokunulmaz, istisna fırlatılır. Doğrulanmış X Long'a sahip imzacı değişmeden bırakılır.
- Sonuç `CadesProfilDenetleyici` ile yeniden doğrulanır; X Long çıkmazsa istisna.
- OpenSSL `cms -verify` üretilen imzayı kabul eder (imzasız nitelikler imzalı veriyi etkilemez).

Açık: EU DSS / Kamu SM / resmî EYP doğrulayıcısı ile çapraz doğrulama yapılmadı. Ayrıca TSA sertifika zinciri hâlâ profil denetleyicisine bağlı değildir.

Gözlem: gerçek EYP imzasında imzasız nitelik sırası ekleme sırasıdır (…2.14, 2.21, 2.22, 2.23, 2.24; DER sıralı değil). Yükseltme artık nitelikleri bu sırayla yazar.

## 12. CAdES-A üretimi (ATSv2)

`CadesProfilYukseltici::arsivYukselt(cades, saglayici, ArsivZamanDamgasiSurumu, algoritma, yenile)`.

- Biçim: yalnız ATSv2 (`1.2.840.113549.1.9.16.2.48`). Standart durumu: ETSI EN 319 122-1 yeni üretimde ATSv3'ü önerir, ATSv2'yi kullanımdan kaldırılmış sayar; EYP mührü örneklerinin ATSv2 olması nedeniyle ATSv2 üretilir. `ArsivZamanDamgasiSurumu` bilerek varsayılansızdır. `AtsV3` açıkça reddedilir (gerçek örnek ve Kamu SM P4 uyumu yok).
- Özet girdisi doğrulamayla ortaktır (`CadesProfilDenetleyici::arsivV2Girdisi`, §8: gerçek mühürlerle sınandı): `encapContentInfo` ‖ `certificates [0]` ‖ `crls [1]` ‖ SignerInfo alanları ‖ damgadan önceki imzasız nitelikler (saklanan sırayla, etiket `0xA1`).
- Yeni damga imzasız kümenin SONUNA eklenir, mevcut nitelikler sıra ve baytlarıyla korunur. Üretilen nitelik sırası gerçek EYP mührüyle aynıdır (…14, 21, 22, 23, 24, 48).
- Ön koşul: doğrulanmış X Long. Doğrulanamayan ya da ATSv3 arşiv damgası olan imzacıya eklenmez. Doğrulanmış arşiv damgası varsa dokunulmaz (damga harcanmaz); `yenile: true` ile üzerine yenisi eklenir ve önceki damgayı kapsar.
- Sağlayıcının damgası istenen özeti taşımalı ve önceki damgalardan eski olmamalı. SignedData yeniden kurulurken sertifika/CRL kümesi değişecekse (mevcut arşiv damgaları bozulurdu) işlem reddedilir; iki gerçek EYP örneği bayt bayt aynı yeniden kurulur.
- Sonuç `CadesProfilDenetleyici` ile yeniden doğrulanır (A `dogrulandi` olmalı); OpenSSL `cms -verify` kabul eder.
- Sınır: damga sunucusu sertifikasının iptal verisi eklenmez; ağ üzerinden uzun ömür için yenileme bu eksiği kapatmaz. EU DSS / Kamu SM / resmî EYP doğrulayıcısıyla çapraz doğrulama yapılmadı.
