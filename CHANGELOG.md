# Değişiklik günlüğü

## [Yayımlanmadı]

### Değişti
- **Kırıcı:** en düşük PHP sürümü 8.2'den 8.4'e çıktı (`php: ^8.4`). CI yalnız PHP 8.4'te çalışır.
- Geliştirme bağımlılığı PHPUnit `^13.0` oldu.

## [0.5.1] - 2026-12-23

### Eklendi
- Zaman damgası sunucusu güveni: `CadesProfilDenetleyici::incele()` ve `Paket::profilDenetle()` isteğe bağlı `SertifikaDenetleyici` alır; T ve arşiv damgalarının sunucu sertifikasının zinciri ve iptali damga anına göre denetlenir (geçersiz: `gecersiz`, eksik kanıt: `mevcut`). `xUzunYukselt` ve `arsivYukselt` zinciri kanıtlanamayan damgayla yükseltmeyi reddeder.
- Opt-in canlı zaman damgası testi (`EYP_TSA_URL` vb. ortam değişkenleri).

## [0.5.0] - 2026-12-23

### Eklendi
- CAdES-A üretimi (`CadesProfilYukseltici::arsivYukselt`, `CadesImzalayici` `arsiv`): doğrulanmış X Long'a ATSv2 arşiv zaman damgası ekler, `yenile: true` ile üzerine yenisini ekler. `ArsivZamanDamgasiSurumu` varsayılansızdır; `AtsV3` bu sürümde açıkça reddedilir. İmzalı nitelikler, imza değeri ve önceki imzasız nitelikler (sıralarıyla) bayt düzeyinde korunur; sertifika/CRL kümesinin yeniden kurulurken değişeceği durumlar reddedilir. Gerçek EYP X Long imzası üzerinde üretilen nitelik sırası gerçek mühürle aynıdır.

### Değişti
- T ve X Long yükseltmesi imzasız nitelikleri artık DER sıralaması yerine ekleme sırasıyla yazar (gerçek EYP örnekleriyle aynı; ATSv2 özeti saklanan sıraya bağlıdır).

### Bilinen sınırlar
- ATSv3/ATSHashIndex üretilmez ve doğrulanmaz; ETSI yeni üretimde ATSv3'ü önerir, ATSv2 yalnız EYP uyumu için üretilir.
- Arşiv damgasının sunucu sertifikası için iptal verisi eklenmez.
- Bağımsız doğrulayıcılarla (EU DSS, Kamu SM, resmî EYP araçları) çapraz doğrulama yapılmadı; yalnız OpenSSL ve iki gerçek EYP 2.x paketiyle sınandı.

## [0.4.1] - 2026-12-23

### Eklendi
- CAdES-C + X Long üretimi (`CadesProfilYukseltici::xUzunYukselt`, `CadesImzalayici` `uzunDonem`): imzacı ve zincirdeki her ara sertifika için OCSP/CRL canlı toplanır, `certificateRefs`, `revocationRefs`, `certValues`, `revocationValues` eklenir; imzalı nitelikler ve imza değeri bayt düzeyinde korunur. İptal edilmiş, zinciri doğrulanamamış, ara iptali denetlenmemiş ya da damgadan eski kanıt reddedilir. Çıktı `CadesProfilDenetleyici` ve OpenSSL ile doğrulanır; kodlama gerçek EYP X Long örnekleriyle aynı biçimdedir.

### Bilinen sınırlar
- CAdES-A üretilmez; ATSv3/ATSHashIndex desteklenmez.
- X Long üretimi iptal kanıtını damgadan eski saymaz; `eskiKanitaIzin: true` ile gevşetilir (kütüphanenin temkinli tercihi, standart maddesi değil).

## [0.4.0] - 2026-12-23

### Eklendi
- CAdES-BES / EPES üretimi (`CadesOlusturucu`): imzalı nitelikler, DER SET OF sıralaması, signingCertificateV2, EPES politikası; RSA PKCS#1 v1.5, RSA-PSS ve ECDSA; yeni imzada SHA-1 yok.
- Harici (iki aşamalı) imzalama: `HariciImzalayici`, değişmez `CadesHazirlik`, ham veri ya da önceden özetlenmiş girdi, imza değeri eklenmeden doğrulanır, sürümlü ve HMAC'li serileştirme (özel anahtar/PIN içermez). Mobil imza operatör kodu yoktur; yalnız hazırlık.
- `CadesImzalayici`: yeni üreticiyi mevcut `Imzalayici` sözleşmesine bağlar, isteğe bağlı CAdES-T yükseltmesi.
- Profil tespiti (`CadesProfilDenetleyici`): imzacı başına BES, EPES, T, C, X Long ve A (ATSv2); yalnız kanıtla doğrulananı `dogrulandi` raporlar. ATSv2 özet girdisi gerçek EYP mühürleriyle doğrulandı.
- Profil yükseltme (`CadesProfilYukseltici::tyeYukselt`): BES/EPES'ten T'ye; imzalı nitelikler ve imza değeri bayt düzeyinde korunur, geçersiz imza reddedilir, tekrar çağrı damga harcamaz.
- Sertifika yolu denetimi: basicConstraints/pathLen, keyUsage, EKU, kritik uzantılar, zayıf imza algoritması, ara sertifika iptali; `SertifikaDenetimi::sonuc()` (`gecerli`/`gecersiz`/`belirsiz`), `SertifikaDenetimPolitikasi`, `SertifikaAmaci`.
- `Paket::profilDenetle()` (EYP 2.x sıkı mod) ve `Paket::imzalariDenetle()`.
- Laravel: `eyazisma.denetim` ayarları ve `EYazismaManager::sertifikaDenetleyici()`.
- `docs/cades-standards.md`: standart bulguları, engeller, gerçek örnek gözlemleri.

### Değişti
- `Paket::dogrula()` açıkça yapısal denetim olarak belgelendi; davranışı değişmedi.
- OCSP: CertID eşleşmesi, `thisUpdate`/`nextUpdate` ve yetkili imzacının süresi denetlenir. CRL: yayıncı, `nextUpdate` zorunlu, kapsam denetimi. Delta/dolaylı/kısmi CRL artık `geçerli` kanıtı sayılmaz.
- Ara sertifikaların iptali varsayılan olarak denetlenir; kanıtlanamazsa sonuç `belirsiz` (eskiden hiç denetlenmezdi). Gevşetmek için `araIptalZorunlu: false`.
- `AkisHttpIstemci` sertleştirildi: genel olmayan adresler reddedilir, yönlendirmeler elle ve her adımda denetlenir, yanıt boyutu sınırlıdır. **Kırıcı olabilir:** özel ağdaki TSA/OCSP için `ozelAdreslereIzin: true` verilmelidir.
- `Cades::birlestir()` arşiv zaman damgası içeren imzacıları birleştirmeyi reddeder (damgayı bozardı).
- CI: `openssl` eklentisi eklendi; workflow izinleri salt okunur, action'lar commit SHA'sına sabitlendi; Dependabot, OpenSSF Scorecard ve CodeQL (yalnız `actions`) eklendi.

### Bilinen sınırlar
- CAdES-C, X Long ve A üretilmez; ATSv3/ATSHashIndex desteklenmez.
- Bağımsız doğrulayıcılarla (EU DSS, Kamu SM, resmî EYP araçları) çapraz doğrulama yapılmadı; yalnız iki gerçek EYP 2.x paketiyle ve OpenSSL ile sınandı. Yayın öncesi açık iş.
- P4 politika özeti resmî kaynaktan doğrulanmadı; kütüphane gömmez.
- Delta/dolaylı CRL, nameConstraints ve politika işleme yok.

## 0.3.1 ve öncesi

Bkz. git etiketleri (`v0.2.0`, `v0.3.0`, `v0.3.1`).

[Yayımlanmadı]: https://github.com/bahricanli/eyazisma/compare/v0.5.1...HEAD
[0.5.1]: https://github.com/bahricanli/eyazisma/compare/v0.5.0...v0.5.1
[0.5.0]: https://github.com/bahricanli/eyazisma/compare/v0.4.1...v0.5.0
[0.4.1]: https://github.com/bahricanli/eyazisma/compare/v0.4.0...v0.4.1
[0.4.0]: https://github.com/bahricanli/eyazisma/compare/v0.3.1...v0.4.0
