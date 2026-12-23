<?php

namespace BahriCanli\EYazisma\Dogrulama;

use BahriCanli\EYazisma\Cades\Cades;
use BahriCanli\EYazisma\Cades\CadesProfilDenetleyici;
use BahriCanli\EYazisma\Cades\Der;
use BahriCanli\EYazisma\Cades\ImzaPolitikasi;
use BahriCanli\EYazisma\Denetim\SertifikaDenetleyici;
use BahriCanli\EYazisma\Enums\CadesProfili;
use BahriCanli\EYazisma\Enums\Seviye;
use BahriCanli\EYazisma\Enums\Surum;
use BahriCanli\EYazisma\Exceptions\EYazismaException;
use BahriCanli\EYazisma\Paket;
use Throwable;

/**
 * "Sıkı mod": EYP 2.x paketindeki elektronik imza ve mührün CAdES biçimini, imzalanan içeriği, politikayı
 * ve profili denetler. `Paket::dogrula()` (yapısal kurallar) ile birlikte, ondan ayrı çalışır.
 *
 * Kapsam ve sınırlar:
 *  - İmza: Paket Özeti'nin bayt bayt aynısını imzalamalı, politika P4, profil en az CAdES-X Long, özet algoritması SHA-2.
 *  - Mühür: Nihai Özet'i imzalamalı, politika P4, profil CAdES-A (arşiv zaman damgası).
 *  - Sertifika zinciri, iptal, zaman damgası sunucusu güveni ve imzacı yetkisi burada denetlenmez (bkz.
 *    `ImzaDenetleyici`). Bu rapordaki başarı nitelikli elektronik imza ya da hukuki geçerlilik anlamına gelmez.
 *  - EYP 1.x paketlerinde sıkı mod uygulanmaz; eski davranış korunur.
 */
final class ProfilDenetimi
{
    private const SHA2 = ['2.16.840.1.101.3.4.2.1', '2.16.840.1.101.3.4.2.2', '2.16.840.1.101.3.4.2.3'];

    private const OID_IMZA_POLITIKASI = '1.2.840.113549.1.9.16.2.15';

    public function denetle(Paket $paket, ?SertifikaDenetleyici $denetleyici = null): Rapor
    {
        if ($paket->surum() === Surum::V1) {
            return new Rapor([new Bulgu(Seviye::Uyari, 'EYP 1.x paketinde sıkı profil denetimi uygulanmaz.')]);
        }

        $bulgular = [];
        $this->bilesen($bulgular, 'Elektronik İmza', $paket->imza(), $paket->paketOzeti(), 'Paket Özeti', CadesProfili::XUzun, $denetleyici);
        $this->bilesen($bulgular, 'Elektronik Mühür', $paket->muhur(), $paket->nihaiOzet(), 'Nihai Özet', CadesProfili::A, $denetleyici);

        $bulgular[] = new Bulgu(Seviye::Uyari, $denetleyici === null
            ? 'Sertifika zinciri, iptal durumu ve zaman damgası sunucusu güveni bu denetimde değerlendirilmedi; profil uygunluğu nitelikli imza ya da hukuki geçerlilik anlamına gelmez.'
            : 'Zaman damgası sunucularının zinciri ve iptali denetlendi; imzacı sertifikasının zinciri ve iptali bu denetimde değerlendirilmedi (bkz. imzalariDenetle); profil uygunluğu nitelikli imza ya da hukuki geçerlilik anlamına gelmez.');

        return new Rapor($bulgular);
    }

    /**
     * @param  list<Bulgu>  $bulgular
     */
    private function bilesen(array &$bulgular, string $etiket, ?string $cades, ?string $beklenen, string $icerikAdi, CadesProfili $gereken, ?SertifikaDenetleyici $denetleyici = null): void
    {
        if ($cades === null || $beklenen === null) {
            $bulgular[] = new Bulgu(Seviye::Hata, "\"{$etiket}\" bileşeni yok; profil denetlenemedi.");

            return;
        }

        try {
            $parca = Cades::yapisi($cades);
            $icerik = Cades::ac($cades)['icerik'];
            $profiller = CadesProfilDenetleyici::incele($cades, $denetleyici);
        } catch (Throwable $hata) {
            $bulgular[] = new Bulgu(Seviye::Hata, "\"{$etiket}\" CAdES olarak işlenemedi: ".$hata->getMessage());

            return;
        }

        if ($icerik !== $beklenen) {
            $bulgular[] = new Bulgu(Seviye::Hata, "\"{$etiket}\", paketteki \"{$icerikAdi}\" bileşeninin bayt bayt aynısını imzalamamış.", $etiket === 'Elektronik İmza' ? 'K.81' : 'K.100');
        }

        foreach ($profiller as $sira => $profil) {
            $kim = "\"{$etiket}\" imzacı ".($sira + 1);

            if ($profil->durum(CadesProfili::Bes) !== 'dogrulandi') {
                $bulgular[] = new Bulgu(Seviye::Hata, "{$kim}: imza matematiksel olarak doğrulanamadı.");

                continue;
            }

            try {
                $alanlar = Der::ogeler(Der::tek($parca['imzacilar'][$sira])['icerik']);
                $ozetOid = Der::oidCoz(Der::ogeler($alanlar[2]['icerik'])[0]['ham']);
                $politika = $this->politika($alanlar);
            } catch (Throwable $hata) {
                $bulgular[] = new Bulgu(Seviye::Hata, "{$kim}: SignerInfo okunamadı: ".$hata->getMessage());

                continue;
            }

            if (! in_array($ozetOid, self::SHA2, true)) {
                $bulgular[] = new Bulgu(Seviye::Hata, "{$kim}: özet algoritması SHA-2 ailesinden değil ({$ozetOid}).");
            }

            if (! in_array('1.2.840.113549.1.9.16.2.47', $profil->nitelikler, true)) {
                $bulgular[] = new Bulgu(Seviye::Hata, "{$kim}: signingCertificateV2 imzalı niteliği yok (SHA-1 signingCertificate kabul edilmez).");
            }

            if (! in_array('1.2.840.113549.1.9.5', $profil->nitelikler, true)) {
                $bulgular[] = new Bulgu(Seviye::Hata, "{$kim}: signingTime imzalı niteliği yok (P4 zorunlu).");
            }

            if ($politika !== ImzaPolitikasi::P4_OID) {
                $bulgular[] = new Bulgu(Seviye::Hata, "{$kim}: imza politikası P4 (".ImzaPolitikasi::P4_OID.') değil: '.($politika ?? 'yok').'.');
            }

            $durum = $profil->durum($gereken);
            $ulasilan = $profil->ulasilan();
            $yeterli = $gereken === CadesProfili::A
                ? $ulasilan === CadesProfili::A
                : in_array($ulasilan, [CadesProfili::XUzun, CadesProfili::A], true);

            if (! $yeterli) {
                $mesaj = "{$kim}: {$gereken->value} profiline ulaşılamadı (ulaşılan: {$ulasilan->value}, {$gereken->value}: {$durum}).";
                $bulgular[] = new Bulgu($durum === 'mevcut' ? Seviye::Uyari : Seviye::Hata, $mesaj.($profil->bulgular === [] ? '' : ' '.implode(' ', $profil->bulgular)));
            }
        }
    }

    /**
     * @param  list<array{etiket: int, ham: string, icerik: string}>  $alanlar
     */
    private function politika(array $alanlar): ?string
    {
        foreach ($alanlar as $alan) {
            if ($alan['etiket'] !== 0xA0) {
                continue;
            }

            foreach (Der::ogeler($alan['icerik']) as $nitelik) {
                $parcalar = Der::ogeler($nitelik['icerik']);

                if (Der::oidCoz($parcalar[0]['ham']) !== self::OID_IMZA_POLITIKASI) {
                    continue;
                }

                $deger = Der::ogeler(Der::ogeler($parcalar[1]['icerik'])[0]['icerik']);

                return Der::oidCoz($deger[0]['ham']);
            }
        }

        return null;
    }
}
