<?php

namespace BahriCanli\EYazisma\Cades;

use BahriCanli\EYazisma\Contracts\ZamanDamgasiSaglayici;
use BahriCanli\EYazisma\Denetim\IptalDurumu;
use BahriCanli\EYazisma\Denetim\SertifikaDenetleyici;
use BahriCanli\EYazisma\Enums\ArsivZamanDamgasiSurumu;
use BahriCanli\EYazisma\Enums\CadesProfili;
use BahriCanli\EYazisma\Enums\ImzaAlgoritmasi;
use BahriCanli\EYazisma\Exceptions\EYazismaException;
use BahriCanli\EYazisma\ZamanDamgasi\DamgaBilgisi;

/**
 * Var olan bir CAdES imzasını bir üst profile taşır. Hiçbir adım imzalı nitelikleri ya da imza değerini
 * değiştirmez (bayt düzeyinde korunur) ve hedef profil kanıtla doğrulanmadan başarı dönmez.
 *
 * Desteklenen: BES/EPES -> T (`tyeYukselt`), T -> C + X Long (`xUzunYukselt`) ve X Long -> A (`arsivYukselt`,
 * yalnız ATSv2; ATSv3 üretilmez). Hedefe ulaşılamıyorsa istisna fırlatılır, düşük profil yüksekmiş gibi sunulmaz.
 */
final class CadesProfilYukseltici
{
    /**
     * Doğrulanmış imza zaman damgası (T) olmayan her imzacıya damga ekler. Zaten doğrulanmış T'si olana
     * dokunmaz ve damga istemez (tekrar çağrı damga harcamaz).
     *
     * @throws EYazismaException imza geçersizse, imzacıda bozuk/doğrulanamayan damga ya da üst profil
     *                           niteliği (C, X, X Long, A) varsa, damga özeti uyuşmuyorsa
     */
    public static function tyeYukselt(string $cades, ZamanDamgasiSaglayici $saglayici, string $algoritma = 'sha256'): string
    {
        $parca = Cades::yapisi($cades);
        $profiller = CadesProfilDenetleyici::incele($cades);

        foreach ($parca['imzacilar'] as $sira => $imzaci) {
            $profil = $profiller[$sira];

            if ($profil->durum(\BahriCanli\EYazisma\Enums\CadesProfili::Bes) !== 'dogrulandi') {
                throw new EYazismaException('İmza doğrulanmadan profil yükseltilemez ('.implode(' ', $profil->bulgular).').');
            }

            $durum = $profil->durum(\BahriCanli\EYazisma\Enums\CadesProfili::T);

            if ($durum === 'dogrulandi') {
                continue;
            }

            if ($durum !== 'eksik') {
                throw new EYazismaException('İmzacıda doğrulanamayan bir imza zaman damgası var; üzerine yenisi eklenmez.');
            }

            foreach ([CadesProfilDenetleyici::OID_SERTIFIKA_BASVURULARI, CadesProfilDenetleyici::OID_IPTAL_BASVURULARI,
                CadesProfilDenetleyici::OID_SERTIFIKA_DEGERLERI, CadesProfilDenetleyici::OID_IPTAL_DEGERLERI,
                CadesProfilDenetleyici::OID_ESC_DAMGASI, CadesProfilDenetleyici::OID_CERT_CRL_DAMGASI,
                CadesProfilDenetleyici::OID_ARSIV_V2, CadesProfilDenetleyici::OID_ARSIV_V3] as $oid) {
                if (in_array($oid, $profil->nitelikler, true)) {
                    throw new EYazismaException('İmzacıda T olmadan üst profil nitelikleri var; yapı tutarsız, damga eklenmedi.');
                }
            }

            $parca['imzacilar'][$sira] = self::damgaEkle($imzaci, $saglayici, $algoritma);
        }

        $yeni = Cades::kur($parca);

        foreach (CadesProfilDenetleyici::incele($yeni) as $profil) {
            if ($profil->durum(\BahriCanli\EYazisma\Enums\CadesProfili::T) !== 'dogrulandi') {
                throw new EYazismaException('Zaman damgası eklendi ama T profili doğrulanamadı: '.implode(' ', $profil->bulgular));
            }
        }

        return $yeni;
    }

    /**
     * Doğrulanmış T'si olan her imzacıya CAdES-C ve X Long niteliklerini ekler: certificateRefs,
     * revocationRefs, certValues ve revocationValues (TS 101 733 §6.2-6.3; Ek A.1 EXPLICIT TAGS). P4'ün
     * istediği düz CAdES-XL budur; escTimeStamp (X) üretilmez.
     *
     * Kanıt, verilen `SertifikaDenetleyici` ile imzacı sertifikası ve zincirindeki her ara sertifika için
     * canlı toplanır (imzacı sertifikası OCSP/CRL, ara sertifikalar OCSP/CRL; güven çıpası hariç). Hiçbir
     * adımda imzalı nitelikler ya da imza değeri değişmez. Sonuç, profil denetleyiciyle yeniden doğrulanır.
     *
     * Reddedilen durumlar (istisna): doğrulanmış T yok; zincir `gecerli` değil; ara sertifika iptali
     * denetlenmemiş (`araIptalZorunlu: false`); sertifika iptal edilmiş; iptal kanıtı (OCSP producedAt,
     * CRL thisUpdate) imza zaman damgasından eski; imzacıda A ya da kısmi C/X nitelikleri var.
     * Eski kanıt kuralı bu kütüphanenin temkinli tercihidir, standart maddesi değildir; CRL ile iptal
     * veren zincirlerde CRL damgadan önce yayımlanmış olabileceğinden `eskiKanitaIzin: true` gerekebilir.
     * Doğrulanmış X Long'u olan imzacıya dokunulmaz.
     *
     * @throws EYazismaException
     */
    public static function xUzunYukselt(string $cades, SertifikaDenetleyici $denetleyici, bool $eskiKanitaIzin = false): string
    {
        $parca = Cades::yapisi($cades);
        $profiller = CadesProfilDenetleyici::incele($cades, $denetleyici);
        $bilgiler = Cades::imzaciBilgileri($cades);
        $blokSertifikalari = Cades::sertifikalar($cades);

        foreach ($parca['imzacilar'] as $sira => $imzaci) {
            $kim = 'İmzacı '.($sira + 1);
            $profil = $profiller[$sira];

            if ($profil->durum(CadesProfili::XUzun) === 'dogrulandi') {
                continue;
            }

            if ($profil->durum(CadesProfili::T) !== 'dogrulandi') {
                throw new EYazismaException("$kim: doğrulanmış imza zaman damgası (T) olmadan X Long üretilemez; önce tyeYukselt().");
            }

            foreach ([CadesProfilDenetleyici::OID_SERTIFIKA_BASVURULARI, CadesProfilDenetleyici::OID_IPTAL_BASVURULARI,
                CadesProfilDenetleyici::OID_SERTIFIKA_DEGERLERI, CadesProfilDenetleyici::OID_IPTAL_DEGERLERI,
                CadesProfilDenetleyici::OID_ESC_DAMGASI, CadesProfilDenetleyici::OID_CERT_CRL_DAMGASI,
                CadesProfilDenetleyici::OID_ARSIV_V2, CadesProfilDenetleyici::OID_ARSIV_V3] as $oid) {
                if (in_array($oid, $profil->nitelikler, true)) {
                    throw new EYazismaException("$kim: imzacıda kısmi ya da üst profil nitelikleri var; yapı tutarsız, X Long eklenmedi.");
                }
            }

            $sertifika = $bilgiler[$sira]['sertifika'] ?? throw new EYazismaException("$kim: imzacı sertifikası bulunamadı.");
            $damga = DamgaBilgisi::coz($bilgiler[$sira]['damga'] ?? throw new EYazismaException("$kim: zaman damgası okunamadı."));

            $parca['imzacilar'][$sira] = self::xUzunEkle($imzaci, $kim, $sertifika, $damga->zaman, $blokSertifikalari, $denetleyici, $eskiKanitaIzin);
        }

        $yeni = Cades::kur($parca);

        foreach (CadesProfilDenetleyici::incele($yeni, $denetleyici) as $sira => $profil) {
            if ($profil->durum(CadesProfili::XUzun) !== 'dogrulandi') {
                throw new EYazismaException('İmzacı '.($sira + 1).': X Long eklendi ama doğrulanamadı: '.implode(' ', $profil->bulgular));
            }
        }

        return $yeni;
    }

    /**
     * @param  list<Sertifika>  $blokSertifikalari
     */
    private static function xUzunEkle(string $imzaci, string $kim, Sertifika $sertifika, \DateTimeImmutable $damgaZamani, array $blokSertifikalari, SertifikaDenetleyici $denetleyici, bool $eskiKanitaIzin): string
    {
        $sonuc = $denetleyici->denetle($sertifika, $blokSertifikalari, $damgaZamani);

        if ($sonuc->sonuc() !== 'gecerli') {
            throw new EYazismaException("$kim: sertifika zinciri doğrulanamadı, X Long üretilemez: ".implode(' ', $sonuc->hatalar ?: [$sonuc->ozet()]));
        }

        $zincir = $sonuc->zincir;
        $araSayisi = count($zincir) - 2;

        if (count($sonuc->halkaIptal) !== max(0, $araSayisi)) {
            throw new EYazismaException("$kim: ara sertifikaların iptal denetimi yapılmamış; X Long için araIptalZorunlu açık olmalı.");
        }

        // Sıra: imzacı (zincir[0]) ile her ara sertifika; güven çıpası için iptal kanıtı gerekmez.
        $kanitlar = [[$sonuc->iptalKaynagi, $sonuc->kanit, $sonuc->iptalTarihi, $sonuc->sertifika->adSoyad]];

        foreach ($sonuc->halkaIptal as $halka) {
            if ($halka['iptal'] !== IptalDurumu::Gecerli) {
                throw new EYazismaException("$kim: {$halka['ad']} için iptal durumu doğrulanamadı.");
            }

            $kanitlar[] = [$halka['kaynak'], $halka['kanit'], $halka['tarih'], $halka['ad']];
        }

        $ozetTanimi = ImzaAlgoritmasi::ozetTanimi('sha256');
        $iptalRefleri = [];
        $crller = [];
        $ocspler = [];

        foreach ($kanitlar as [$kaynak, $ham, $tarih, $ad]) {
            if ($ham === null || ! in_array($kaynak, ['ocsp', 'crl'], true)) {
                throw new EYazismaException("$kim: $ad için iptal kanıtı toplanamadı.");
            }

            if ($tarih !== null) {
                throw new EYazismaException("$kim: $ad sertifikası iptal edilmiş görünüyor; X Long üretilmez.");
            }

            $kanit = IptalKaniti::coz($kaynak, $ham);

            if (! $eskiKanitaIzin && $kanit->zaman < $damgaZamani) {
                throw new EYazismaException("$kim: $ad için iptal kanıtı imza zaman damgasından eski; damgadan sonraki durumu kanıtlamaz (bilinçli kabul için eskiKanitaIzin).");
            }

            $ozet = Der::dizi($ozetTanimi, Der::oktet(hash('sha256', $kanit->deger, true)));

            if ($kanit->tur === 'ocsp') {
                $ocspler[] = $kanit->deger;
                $iptalRefleri[] = Der::dizi(Der::kodla(0xA1, Der::dizi(Der::dizi(Der::dizi(Der::dizi($kanit->kimlik, $kanit->zamanDer), $ozet)))));
            } else {
                $crller[] = $kanit->deger;
                $iptalRefleri[] = Der::dizi(Der::kodla(0xA0, Der::dizi(Der::dizi(Der::dizi($ozet, $kanit->kimlik)))));
            }
        }

        $ustler = array_slice($zincir, 1);
        $sertifikaRefleri = array_map(fn (Sertifika $ust) => Der::dizi(
            Der::dizi($ozetTanimi, Der::oktet(hash('sha256', $ust->der(), true))),
            Der::dizi(Der::dizi(Der::kodla(0xA4, $ust->yayinciDer())), Der::tamsayi($ust->seriBaytlari())),
        ), $ustler);
        $degerler = Der::dizi(...array_merge(
            $crller === [] ? [] : [Der::kodla(0xA0, Der::dizi(...$crller))],
            $ocspler === [] ? [] : [Der::kodla(0xA1, Der::dizi(...$ocspler))],
        ));

        $alanlar = Der::ogeler(Der::tek($imzaci)['icerik']);
        $imzasizlar = end($alanlar)['etiket'] === 0xA1 ? array_column(Der::ogeler(array_pop($alanlar)['icerik']), 'ham') : [];

        foreach ([
            [CadesProfilDenetleyici::OID_SERTIFIKA_BASVURULARI, Der::dizi(...$sertifikaRefleri)],
            [CadesProfilDenetleyici::OID_IPTAL_BASVURULARI, Der::dizi(...$iptalRefleri)],
            [CadesProfilDenetleyici::OID_SERTIFIKA_DEGERLERI, Der::dizi(...array_map(fn (Sertifika $ust) => $ust->der(), $ustler))],
            [CadesProfilDenetleyici::OID_IPTAL_DEGERLERI, $degerler],
        ] as [$oid, $deger]) {
            $imzasizlar[] = Der::dizi(Der::oid($oid), Der::kodla(0x31, $deger));
        }

        // İmzalı nitelikler ve imza değeri ham baytlarıyla aynen kalır; yalnız imzasız küme genişler.
        return Der::dizi(...[...array_column($alanlar, 'ham'), Der::kodla(0xA1, implode('', $imzasizlar))]);
    }

    /**
     * Doğrulanmış X Long'u olan her imzacıya arşiv zaman damgası (CAdES-A) ekler ya da yeniler.
     *
     * Yalnız `AtsV2` üretilir (EYP mühürlerinde gözlenen biçim; özet girdisi gerçek mühürlerle sınandı,
     * docs/cades-standards.md §8). ETSI EN 319 122-1 yeni üretimde ATSv3'ü önerir; `AtsV3` burada kapalıdır.
     * Damga, SignedData'nın `encapContentInfo`, `certificates`, `crls` ve imzacının tüm alanları ile damgadan
     * önceki imzasız niteliklerin özetidir; yeni damga imzasız kümenin SONUNA, sıra bozulmadan eklenir.
     *
     * Reddedilen durumlar (istisna): doğrulanmış X Long yok; doğrulanamayan ya da ATSv3 arşiv damgası var;
     * sağlayıcı istenen özeti taşımayan ya da önceki damgalardan eski bir damga verdi; SignedData yeniden
     * kurulurken sertifika/CRL kümesi değişecekti (mevcut arşiv damgaları bozulurdu).
     * Doğrulanmış arşiv damgası olan imzacıya dokunulmaz; `yenile: true` ile üzerine yenisi eklenir
     * (zaman damgası algoritması zayıflamadan önce uzun ömür için).
     *
     * `$denetleyici` verilirse mevcut ve yeni zaman damgalarının sunucu sertifikası zincirleri de denetlenir.
     * Bilinen sınır: damga sunucusu sertifikasının iptal verisi imzaya eklenmez; yenileme bunu telafi etmez.
     *
     * @throws EYazismaException
     */
    public static function arsivYukselt(string $cades, ZamanDamgasiSaglayici $saglayici, ArsivZamanDamgasiSurumu $surum, string $algoritma = 'sha256', bool $yenile = false, ?SertifikaDenetleyici $denetleyici = null): string
    {
        if ($surum === ArsivZamanDamgasiSurumu::AtsV3) {
            throw new EYazismaException('ATSv3 (ATSHashIndex) bu sürümde üretilmez: gerçek örnek ve Kamu SM P4 uyumu doğrulanmadı.');
        }

        if (! in_array($algoritma, ['sha256', 'sha384', 'sha512'], true)) {
            throw new EYazismaException("Arşiv damgası için desteklenmeyen özet: {$algoritma}.");
        }

        $sd = CadesProfilDenetleyici::imzaliVeriParcalari($cades);
        $parca = Cades::yapisi($cades);

        if (CadesProfilDenetleyici::imzaliVeriParcalari(Cades::kur($parca)) !== $sd) {
            throw new EYazismaException('SignedData yeniden kurulurken sertifika/CRL kümesi değişecek; mevcut arşiv damgaları bozulacağından işlem reddedildi.');
        }

        $profiller = CadesProfilDenetleyici::incele($cades, $denetleyici);
        $degisen = [];

        foreach ($parca['imzacilar'] as $sira => $imzaci) {
            $kim = 'İmzacı '.($sira + 1);
            $profil = $profiller[$sira];
            $durum = $profil->durum(CadesProfili::A);

            if (in_array(CadesProfilDenetleyici::OID_ARSIV_V3, $profil->nitelikler, true)) {
                throw new EYazismaException("$kim: ATSv3 arşiv damgası var; bu sürüm ATSv3'ü doğrulamaz ya da üzerine eklemez.");
            }

            if ($durum === 'dogrulandi' && ! $yenile) {
                continue;
            }

            if ($durum !== 'dogrulandi' && $durum !== 'eksik') {
                throw new EYazismaException("$kim: doğrulanamayan bir arşiv damgası var; üzerine yenisi eklenmez.");
            }

            if ($profil->durum(CadesProfili::XUzun) !== 'dogrulandi') {
                throw new EYazismaException("$kim: doğrulanmış X Long olmadan arşiv damgası eklenemez; önce xUzunYukselt().");
            }

            $parca['imzacilar'][$sira] = self::arsivEkle($imzaci, $kim, $sd, $saglayici, $algoritma);
            $degisen[] = $sira;
        }

        if ($degisen === []) {
            return $cades;
        }

        $yeni = Cades::kur($parca);

        if (CadesProfilDenetleyici::imzaliVeriParcalari($yeni) !== $sd) {
            throw new EYazismaException('Arşiv damgası sonrası SignedData sertifika/CRL kümesi değişti; sonuç atıldı.');
        }

        $sonuc = CadesProfilDenetleyici::incele($yeni, $denetleyici);

        // kur() imzacı kümesini DER sırasına dizer; değişen imzacıyı baytlarıyla bulup denetle.
        $yeniImzacilar = Cades::yapisi($yeni)['imzacilar'];

        foreach ($degisen as $sira) {
            $yeniSira = array_search($parca['imzacilar'][$sira], $yeniImzacilar, true);

            if ($yeniSira === false) {
                throw new EYazismaException('İmzacı '.($sira + 1).': yeniden kurulan imzada bulunamadı; sonuç atıldı.');
            }

            if ($sonuc[$yeniSira]->durum(CadesProfili::A) !== 'dogrulandi') {
                throw new EYazismaException('İmzacı '.($sira + 1).': arşiv damgası eklendi ama doğrulanamadı: '.implode(' ', $sonuc[$yeniSira]->bulgular));
            }
        }

        return $yeni;
    }

    /**
     * @param  array{encap: string, sertifikalar: string, iptaller: string}  $sd
     */
    private static function arsivEkle(string $imzaci, string $kim, array $sd, ZamanDamgasiSaglayici $saglayici, string $algoritma): string
    {
        $alanlar = Der::ogeler(Der::tek($imzaci)['icerik']);
        $onceki = [];
        $enGec = null;

        if (end($alanlar)['etiket'] === 0xA1) {
            foreach (Der::ogeler(end($alanlar)['icerik']) as $nitelik) {
                $parcalar = Der::ogeler($nitelik['icerik']);
                $oid = Der::oidCoz($parcalar[0]['ham']);
                $onceki[] = $nitelik['ham'];

                if (in_array($oid, [CadesProfilDenetleyici::OID_ZAMAN_DAMGASI, CadesProfilDenetleyici::OID_ARSIV_V2], true)) {
                    $zaman = DamgaBilgisi::coz(Der::ogeler($parcalar[1]['icerik'])[0]['ham'])->zaman;
                    $enGec = $enGec === null || $zaman > $enGec ? $zaman : $enGec;
                }
            }
        }

        $girdi = CadesProfilDenetleyici::arsivV2Girdisi($sd, $alanlar, $onceki);
        $damga = $saglayici->damga(hash($algoritma, $girdi, true), $algoritma);
        $bilgi = DamgaBilgisi::coz($damga);

        if ($bilgi->algoritma !== $algoritma || ! hash_equals(hash($algoritma, $girdi, true), $bilgi->ozet)) {
            throw new EYazismaException("$kim: zaman damgası istenen arşiv özetini taşımıyor.");
        }

        if ($enGec !== null && $bilgi->zaman < $enGec) {
            throw new EYazismaException("$kim: arşiv damgası önceki damgalardan eski; zaman sırası bozulurdu.");
        }

        $onceki[] = Der::dizi(Der::oid(CadesProfilDenetleyici::OID_ARSIV_V2), Der::kodla(0x31, $damga));

        // Sıra korunur (DER sıralaması YOK): ATSv2 özeti damgadan önceki niteliklerin saklanan sırasına bağlıdır.
        $imzasiz = Der::kodla(0xA1, implode('', $onceki));

        if (end($alanlar)['etiket'] === 0xA1) {
            array_pop($alanlar);
        }

        return Der::dizi(...[...array_column($alanlar, 'ham'), $imzasiz]);
    }

    private static function damgaEkle(string $imzaci, ZamanDamgasiSaglayici $saglayici, string $algoritma): string
    {
        $alanlar = Der::ogeler(Der::tek($imzaci)['icerik']);
        $imzasizlar = [];

        if (end($alanlar)['etiket'] === 0xA1) {
            $imzasizlar = array_column(Der::ogeler(array_pop($alanlar)['icerik']), 'ham');
        }

        $imzaDegeri = end($alanlar)['icerik'];
        $damga = $saglayici->damga(hash($algoritma, $imzaDegeri, true), $algoritma);
        $bilgi = DamgaBilgisi::coz($damga);

        if ($bilgi->algoritma !== $algoritma || ! hash_equals(hash($algoritma, $imzaDegeri, true), $bilgi->ozet)) {
            throw new EYazismaException('Zaman damgası istenen imza değerinin özetini taşımıyor.');
        }

        $imzasizlar[] = Der::dizi(Der::oid(CadesProfilDenetleyici::OID_ZAMAN_DAMGASI), Der::kodla(0x31, $damga));

        // İmzalı nitelikler ve imza değeri ham baytlarıyla aynen kalır; yalnız imzasız küme genişler.
        return Der::dizi(...[...array_column($alanlar, 'ham'), Der::kodla(0xA1, implode('', $imzasizlar))]);
    }
}
