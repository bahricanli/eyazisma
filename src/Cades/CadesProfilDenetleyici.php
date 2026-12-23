<?php

namespace BahriCanli\EYazisma\Cades;

use BahriCanli\EYazisma\Denetim\SertifikaAmaci;
use BahriCanli\EYazisma\Denetim\SertifikaDenetleyici;
use BahriCanli\EYazisma\Enums\CadesProfili;
use BahriCanli\EYazisma\Exceptions\EYazismaException;
use BahriCanli\EYazisma\ZamanDamgasi\DamgaBilgisi;

/**
 * Her imzacının ulaştığı CAdES profilini ayrı ayrı belirler (BES, EPES, T, C, X, X Long, A).
 *
 * Kapsam kriptografik ve yapısal tutarlılıktır: imza matematiği, imza zaman damgasının özeti ve imzası,
 * sertifika ve iptal başvurularının gerçek verilerle eşleşmesi. Sertifika zincirinin güvenilirliği, iptal
 * durumunun içeriği ve profil politikasına uygunluk burada denetlenmez; onlar `Denetim` sınıflarının işidir.
 *
 * Dürüstlük kuralı: doğrulanamayan nitelik `mevcut` olarak raporlanır, hiçbir zaman `dogrulandi` olarak değil.
 * Şu an doğrulama kodu olmayanlar: X (escTimeStamp/certCRLTimestamp özet girdisi RFC 5126'da belirsiz) ve
 * A (ATSv2/ATSv3 doğrulaması henüz yazılmadı; docs/cades-standards.md §4 engel 4 ve 8).
 */
final class CadesProfilDenetleyici
{
    public const OID_IMZA_POLITIKASI = '1.2.840.113549.1.9.16.2.15';

    public const OID_ZAMAN_DAMGASI = '1.2.840.113549.1.9.16.2.14';

    public const OID_SERTIFIKA_BASVURULARI = '1.2.840.113549.1.9.16.2.21';

    public const OID_IPTAL_BASVURULARI = '1.2.840.113549.1.9.16.2.22';

    public const OID_SERTIFIKA_DEGERLERI = '1.2.840.113549.1.9.16.2.23';

    public const OID_IPTAL_DEGERLERI = '1.2.840.113549.1.9.16.2.24';

    public const OID_ESC_DAMGASI = '1.2.840.113549.1.9.16.2.25';

    public const OID_CERT_CRL_DAMGASI = '1.2.840.113549.1.9.16.2.26';

    public const OID_ARSIV_V2 = '1.2.840.113549.1.9.16.2.48';

    public const OID_ARSIV_V3 = '0.4.0.1733.2.4';

    private const HASH_OID = [
        '1.3.14.3.2.26' => 'sha1',
        '2.16.840.1.101.3.4.2.1' => 'sha256',
        '2.16.840.1.101.3.4.2.2' => 'sha384',
        '2.16.840.1.101.3.4.2.3' => 'sha512',
    ];

    /**
     * `$denetleyici` verilirse zaman damgası (T ve arşiv) sunucu sertifikasının zinciri ve iptali de damga anına
     * göre denetlenir; kanıt eksikse ilgili profil `mevcut`, geçersizse `gecersiz` olur. Verilmezse bu denetim
     * yapılmaz ve bulgu bunu açıkça yazar.
     *
     * @return list<ImzaciProfili> imza bloğundaki sıraya göre
     */
    public static function incele(string $cades, ?SertifikaDenetleyici $denetleyici = null): array
    {
        $parca = Cades::yapisi($cades);
        $tumSertifikalar = array_values(array_filter($parca['sertifikalar'], fn (string $der) => $der[0] === "\x30"));
        $ayrik = count(Der::ogeler(Der::tek($parca['icerik'])['icerik'])) < 2;
        $imzaGecerli = null;

        if (! $ayrik) {
            try {
                Cades::ac($cades);
                $imzaGecerli = true;
            } catch (EYazismaException) {
                $imzaGecerli = false;
            }
        }

        $sd = self::imzaliVeriParcalari($cades);

        return array_map(
            fn (string $imzaci) => self::imzaciyiIncele($imzaci, $tumSertifikalar, $ayrik, $imzaGecerli, $sd, $denetleyici),
            $parca['imzacilar'],
        );
    }

    /**
     * @param  list<string>  $tumSertifikalar
     * @param  array{encap: string, sertifikalar: string, iptaller: string}  $sd
     */
    private static function imzaciyiIncele(string $imzaci, array $tumSertifikalar, bool $ayrik, ?bool $imzaGecerli, array $sd, ?SertifikaDenetleyici $denetleyici): ImzaciProfili
    {
        $alanlar = Der::ogeler(Der::tek($imzaci)['icerik']);
        $imzali = [];
        $imzasiz = [];
        $imzasizHam = [];
        $imzaDegeri = null;

        foreach (array_slice($alanlar, 3) as $alan) {
            if ($alan['etiket'] === 0xA0) {
                $imzali = self::nitelikler($alan['icerik']);
            } elseif ($alan['etiket'] === 0xA1) {
                $imzasiz = self::nitelikler($alan['icerik']);

                foreach (Der::ogeler($alan['icerik']) as $nitelik) {
                    $imzasizHam[] = [Der::oidCoz(Der::ogeler($nitelik['icerik'])[0]['ham']), $nitelik['ham']];
                }
            } elseif ($alan['etiket'] === 0x04) {
                $imzaDegeri = $alan['icerik'];
            }
        }

        $durum = array_fill_keys(array_map(fn (CadesProfili $p) => $p->value, CadesProfili::cases()), 'eksik');
        unset($durum[CadesProfili::Yok->value]);
        $bulgu = [];
        $oidler = array_values(array_unique([...array_keys($imzali), ...array_keys($imzasiz)]));

        // BES
        $zorunlu = [
            'contentType' => isset($imzali['1.2.840.113549.1.9.3']),
            'messageDigest' => isset($imzali['1.2.840.113549.1.9.4']),
            'signingCertificate' => isset($imzali['1.2.840.113549.1.9.16.2.47']) || isset($imzali['1.2.840.113549.1.9.16.2.12']),
        ];

        foreach (array_keys(array_filter($zorunlu, fn ($var) => ! $var)) as $eksik) {
            $bulgu[] = "BES için zorunlu imzalı nitelik yok: {$eksik}.";
        }

        if (! in_array(false, $zorunlu, true)) {
            if ($ayrik) {
                $durum['bes'] = 'mevcut';
                $bulgu[] = 'Ayrık imza: içerik verilmeden imza doğrulanamadı.';
            } elseif ($imzaGecerli === true) {
                $durum['bes'] = 'dogrulandi';
            } else {
                $durum['bes'] = 'gecersiz';
                $bulgu[] = 'İmza matematiksel olarak doğrulanamadı.';
            }

            if (isset($imzali['1.2.840.113549.1.9.16.2.12']) && ! isset($imzali['1.2.840.113549.1.9.16.2.47'])) {
                $bulgu[] = 'signingCertificate (SHA-1) kullanılmış; signingCertificateV2 beklenir.';
            }
        }

        // EPES
        if (isset($imzali[self::OID_IMZA_POLITIKASI]) && $durum['bes'] !== 'eksik') {
            $durum['epes'] = $durum['bes'];
            $bulgu[] = 'Politika özeti gerçek politika belgesiyle karşılaştırılmadı.';
        }

        // T
        if (isset($imzasiz[self::OID_ZAMAN_DAMGASI])) {
            [$durum['t'], $not] = self::imzaDamgasi($imzasiz[self::OID_ZAMAN_DAMGASI], $imzaDegeri, $denetleyici);
            $bulgu = [...$bulgu, ...$not];
        }

        // C
        $sertifikaDegerleri = isset($imzasiz[self::OID_SERTIFIKA_DEGERLERI]) ? self::sertifikaListesi($imzasiz[self::OID_SERTIFIKA_DEGERLERI]) : null;
        $iptalDegerleri = isset($imzasiz[self::OID_IPTAL_DEGERLERI]) ? self::iptalDegerleri($imzasiz[self::OID_IPTAL_DEGERLERI]) : null;

        if (isset($imzasiz[self::OID_SERTIFIKA_BASVURULARI]) || isset($imzasiz[self::OID_IPTAL_BASVURULARI])) {
            if (! isset($imzasiz[self::OID_SERTIFIKA_BASVURULARI], $imzasiz[self::OID_IPTAL_BASVURULARI])) {
                $durum['c'] = 'gecersiz';
                $bulgu[] = 'certificateRefs ve revocationRefs birlikte bulunmalı.';
            } else {
                [$durum['c'], $not] = self::basvurular(
                    $imzasiz[self::OID_SERTIFIKA_BASVURULARI],
                    $imzasiz[self::OID_IPTAL_BASVURULARI],
                    [...$tumSertifikalar, ...($sertifikaDegerleri ?? [])],
                    $iptalDegerleri,
                );
                $bulgu = [...$bulgu, ...$not];
            }

            if ($durum['t'] !== 'dogrulandi' && $durum['c'] === 'dogrulandi') {
                $durum['c'] = 'mevcut';
                $bulgu[] = 'C başvuruları var ama doğrulanmış imza zaman damgası (T) yok.';
            }
        }

        // X
        foreach ([self::OID_ESC_DAMGASI, self::OID_CERT_CRL_DAMGASI] as $oid) {
            if (isset($imzasiz[$oid])) {
                $durum['x'] = 'mevcut';
                $bulgu[] = "X damgası ({$oid}) var; özet girdisi standartta belirsiz olduğundan doğrulanmadı.";
            }
        }

        // X Long: değerler başvurularla tutarlı olmalı (P4 böyle: X damgası şart değil).
        if ($sertifikaDegerleri !== null && $iptalDegerleri !== null) {
            $durum['x-uzun'] = $durum['c'] === 'dogrulandi' ? 'dogrulandi' : ($durum['c'] === 'gecersiz' ? 'gecersiz' : 'mevcut');

            if ($durum['x-uzun'] !== 'dogrulandi') {
                $bulgu[] = 'certValues/revocationValues var ama başvurularla eşleşmesi kanıtlanamadı.';
            }
        } elseif ($sertifikaDegerleri !== null || $iptalDegerleri !== null) {
            $bulgu[] = 'certValues ve revocationValues birlikte bulunmalı.';
        }

        // A: ATSv2 gerçek bir EYP mührüyle sınanan kurala göre doğrulanır (self::arsivV2). ATSv3 doğrulanmaz.
        if (isset($imzasiz[self::OID_ARSIV_V3])) {
            $durum['a'] = 'mevcut';
            $bulgu[] = 'Arşiv zaman damgası (ATSv3) var; doğrulaması uygulanmadı (belirsiz).';
        }

        if (isset($imzasiz[self::OID_ARSIV_V2])) {
            [$durum['a'], $not] = self::arsivV2($alanlar, $imzasizHam, $sd, $denetleyici);
            $bulgu = [...$bulgu, ...$not];

            if ($durum['a'] === 'dogrulandi' && $durum['x-uzun'] !== 'dogrulandi') {
                $durum['a'] = 'mevcut';
                $bulgu[] = 'ATSv2 öncesinde doğrulanmış X Long verisi (certValues/revocationValues) yok.';
            }
        }

        return new ImzaciProfili($durum, $oidler, $bulgu);
    }

    /**
     * @return array<string, string> OID => ilk nitelik değerinin ham DER'i
     */
    private static function nitelikler(string $kume): array
    {
        $sonuc = [];

        foreach (Der::ogeler($kume) as $nitelik) {
            $parcalar = Der::ogeler($nitelik['icerik']);

            if (count($parcalar) < 2) {
                continue;
            }

            $oid = Der::oidCoz($parcalar[0]['ham']);
            $sonuc[$oid] ??= Der::ogeler($parcalar[1]['icerik'])[0]['ham'] ?? '';
        }

        return $sonuc;
    }

    /**
     * @return array{0: string, 1: list<string>}
     */
    private static function imzaDamgasi(string $damga, ?string $imzaDegeri, ?SertifikaDenetleyici $denetleyici): array
    {
        if ($imzaDegeri === null) {
            return ['gecersiz', ['İmza değeri okunamadı.']];
        }

        try {
            $bilgi = DamgaBilgisi::coz($damga);
        } catch (EYazismaException $e) {
            return ['gecersiz', ['İmza zaman damgası okunamadı ya da imzası bozuk: '.$e->getMessage()]];
        }

        if (! in_array($bilgi->algoritma, ['sha256', 'sha384', 'sha512'], true)) {
            return ['mevcut', ["İmza zaman damgası desteklenmeyen özet kullanıyor: {$bilgi->algoritma}."]];
        }

        if (! hash_equals(hash($bilgi->algoritma, $imzaDegeri, true), $bilgi->ozet)) {
            return ['gecersiz', ['İmza zaman damgasının özeti imza değeriyle uyuşmuyor.']];
        }

        $not = $denetleyici === null ? ['Damga sunucusu sertifikasının zincir güveni ve iptali bu denetimde değerlendirilmedi.'] : [];

        if ($bilgi->sunucu === null) {
            return ['mevcut', [...$not, 'Damga belirtecinde damga sunucusu sertifikası yok; EKU denetlenemedi.']];
        }

        $eku = (string) (openssl_x509_parse($bilgi->sunucu->pem)['extensions']['extendedKeyUsage'] ?? '');

        if (! str_contains($eku, 'Time Stamping')) {
            return ['gecersiz', [...$not, 'Damga sunucusu sertifikasında timeStamping genişletilmiş anahtar kullanımı yok.']];
        }

        if ($denetleyici !== null) {
            [$sonuc, $sunucuNotu] = self::sunucuDenetle($bilgi, $denetleyici, 'İmza zaman damgası');

            if ($sonuc !== 'gecerli') {
                return [$sonuc === 'gecersiz' ? 'gecersiz' : 'mevcut', [...$not, $sunucuNotu]];
            }
        }

        return ['dogrulandi', $not];
    }

    /**
     * Damga sunucusu sertifikasının zincirini ve iptalini damga anına göre denetler (amaç: zaman damgası).
     * Eksik kanıt `gecerli` sayılmaz.
     *
     * @return array{0: string, 1: string} [gecerli|gecersiz|belirsiz, açıklama]
     */
    private static function sunucuDenetle(DamgaBilgisi $bilgi, SertifikaDenetleyici $denetleyici, string $ad): array
    {
        try {
            $sonuc = $denetleyici->denetle(
                $bilgi->sunucu,
                array_map(Sertifika::pemden(...), $bilgi->sertifikalar),
                $bilgi->zaman,
                SertifikaAmaci::ZamanDamgasi,
            );
        } catch (EYazismaException $e) {
            return ['belirsiz', "{$ad} sunucu sertifikası denetlenemedi: ".$e->getMessage()];
        }

        return match ($sonuc->sonuc()) {
            'gecerli' => ['gecerli', ''],
            'gecersiz' => ['gecersiz', "{$ad} sunucu sertifikası geçersiz: ".$sonuc->ozet()],
            default => ['belirsiz', "{$ad} sunucu sertifikası doğrulanamadı (belirsiz): ".$sonuc->ozet()],
        };
    }

    /**
     * @return list<string>|null sertifikaların DER'leri
     */
    private static function sertifikaListesi(string $nitelik): ?array
    {
        try {
            return array_column(Der::ogeler(Der::tek($nitelik)['icerik']), 'ham');
        } catch (EYazismaException) {
            return null;
        }
    }

    /**
     * @return array{crl: list<string>, ocsp: list<string>}|null
     */
    private static function iptalDegerleri(string $nitelik): ?array
    {
        try {
            $sonuc = ['crl' => [], 'ocsp' => []];

            foreach (Der::ogeler(Der::tek($nitelik)['icerik']) as $alan) {
                // Ek A.1: EXPLICIT TAGS; [0]/[1] içinde SEQUENCE OF vardır.
                $liste = array_column(Der::ogeler(Der::tek($alan['icerik'])['icerik']), 'ham');

                if ($alan['etiket'] === 0xA0) {
                    $sonuc['crl'] = $liste;
                } elseif ($alan['etiket'] === 0xA1) {
                    $sonuc['ocsp'] = $liste;
                }
            }

            return $sonuc;
        } catch (EYazismaException) {
            return null;
        }
    }

    /**
     * OtherHash CHOICE: ham OCTET STRING (SHA-1) ya da SEQUENCE { AlgorithmIdentifier, OCTET STRING }.
     *
     * @param  array{etiket: int, ham: string, icerik: string}  $oge
     * @return array{0: string, 1: string}|null [algoritma, özet]
     */
    private static function digerOzet(array $oge): ?array
    {
        if ($oge['etiket'] === 0x04) {
            return ['sha1', $oge['icerik']];
        }

        if ($oge['etiket'] !== 0x30) {
            return null;
        }

        $parcalar = Der::ogeler($oge['icerik']);

        if (count($parcalar) !== 2) {
            return null;
        }

        $oid = Der::oidCoz(Der::ogeler($parcalar[0]['icerik'])[0]['ham']);
        $algoritma = self::HASH_OID[$oid] ?? null;

        return $algoritma === null ? null : [$algoritma, $parcalar[1]['icerik']];
    }

    /**
     * Sertifika ve iptal başvurularını gerçek verilerle eşleştirir.
     *
     * @param  list<string>  $sertifikalar  imza bloğundaki ve certValues içindeki sertifikalar
     * @param  array{crl: list<string>, ocsp: list<string>}|null  $iptalDegerleri
     * @return array{0: string, 1: list<string>}
     */
    private static function basvurular(string $sertifikaBasvurulari, string $iptalBasvurulari, array $sertifikalar, ?array $iptalDegerleri): array
    {
        $bulgu = [];

        try {
            $sertifikaRefleri = Der::ogeler(Der::tek($sertifikaBasvurulari)['icerik']);
            $iptalRefleri = Der::ogeler(Der::tek($iptalBasvurulari)['icerik']);
        } catch (EYazismaException) {
            return ['gecersiz', ['Sertifika ya da iptal başvuruları ayrıştırılamadı.']];
        }

        $eksikSertifika = 0;

        foreach ($sertifikaRefleri as $ref) {
            $ozet = self::digerOzet(Der::ogeler($ref['icerik'])[0] ?? ['etiket' => 0, 'ham' => '', 'icerik' => '']);

            if ($ozet === null) {
                return ['gecersiz', ['certificateRefs içinde okunamayan sertifika özeti var.']];
            }

            $bulundu = false;

            foreach ($sertifikalar as $der) {
                if (hash_equals(hash($ozet[0], $der, true), $ozet[1])) {
                    $bulundu = true;
                    break;
                }
            }

            $eksikSertifika += $bulundu ? 0 : 1;
        }

        if ($eksikSertifika > 0) {
            $bulgu[] = "{$eksikSertifika} sertifika başvurusu imza bloğundaki ya da certValues içindeki sertifikalarla eşleşmiyor.";
        }

        if ($iptalRefleri === []) {
            return ['gecersiz', [...$bulgu, 'revocationRefs boş.']];
        }

        if ($iptalDegerleri === null) {
            return ['mevcut', [...$bulgu, 'revocationValues yok: iptal başvuruları gerçek verilerle eşleştirilemedi.']];
        }

        $eslesmeyen = 0;
        $toplam = 0;

        foreach ($iptalRefleri as $ref) {
            foreach (Der::ogeler($ref['icerik']) as $liste) {
                $hedef = $liste['etiket'] === 0xA0 ? $iptalDegerleri['crl'] : ($liste['etiket'] === 0xA1 ? $iptalDegerleri['ocsp'] : null);

                if ($hedef === null) {
                    $bulgu[] = 'Desteklenmeyen otherRev başvurusu var.';

                    continue;
                }

                // EXPLICIT [0]/[1] > CRLListID/OcspListID SEQUENCE > SEQUENCE OF girdiler
                $liste_dizisi = Der::ogeler(Der::tek($liste['icerik'])['icerik'])[0] ?? null;
                $girdiler = $liste_dizisi === null ? [] : Der::ogeler($liste_dizisi['icerik']);

                foreach ($girdiler as $girdi) {
                    $parcalar = Der::ogeler($girdi['icerik']);
                    // CRL: crlHash ilk alan; OCSP: ocspIdentifier ilk, ocspRepHash (isteğe bağlı) ikinci alan.
                    $ozetOgesi = $liste['etiket'] === 0xA0 ? ($parcalar[0] ?? null) : ($parcalar[1] ?? null);
                    $toplam++;

                    if ($ozetOgesi === null) {
                        $eslesmeyen++;
                        $bulgu[] = 'OCSP başvurusunda ocspRepHash yok; yanıt yer değiştirme saldırısına karşı bağlanmamış.';

                        continue;
                    }

                    $ozet = self::digerOzet($ozetOgesi);
                    $bulundu = false;

                    foreach ($hedef as $deger) {
                        if ($ozet !== null && hash_equals(hash($ozet[0], $deger, true), $ozet[1])) {
                            $bulundu = true;
                            break;
                        }
                    }

                    $eslesmeyen += $bulundu ? 0 : 1;
                }
            }
        }

        if ($toplam === 0) {
            return ['gecersiz', [...$bulgu, 'revocationRefs içinde CRL ya da OCSP başvurusu yok.']];
        }

        if ($eslesmeyen > 0) {
            return ['gecersiz', [...$bulgu, "{$eslesmeyen} iptal başvurusu revocationValues içindeki verilerle eşleşmiyor."]];
        }

        return [$eksikSertifika > 0 ? 'mevcut' : 'dogrulandi', $bulgu];
    }

    /**
     * SignedData'nın saklanan hâliyle ham parçaları (ATSv2 özet girdisi için yeniden kodlanmamalı).
     *
     * @return array{encap: string, sertifikalar: string, iptaller: string}
     */
    public static function imzaliVeriParcalari(string $cades): array
    {
        $icerikBilgisi = Der::ogeler(Der::tek($cades)['icerik']);
        $alanlar = Der::ogeler(Der::tek($icerikBilgisi[1]['icerik'])['icerik']);
        $sonuc = ['encap' => $alanlar[2]['ham'], 'sertifikalar' => '', 'iptaller' => ''];

        foreach ($alanlar as $alan) {
            if ($alan['etiket'] === 0xA0) {
                $sonuc['sertifikalar'] = $alan['ham'];
            } elseif ($alan['etiket'] === 0xA1) {
                $sonuc['iptaller'] = $alan['ham'];
            }
        }

        return $sonuc;
    }

    /**
     * ATSv2 özet girdisi; hem doğrulama hem üretim bunu kullanır (kural gerçek EYP mühürleriyle sınandı).
     *
     * @param  array{encap: string, sertifikalar: string, iptaller: string}  $sd
     * @param  list<array{etiket: int, ham: string, icerik: string}>  $alanlar  SignerInfo alanları
     * @param  list<string>  $onceki  damgadan ÖNCEKİ imzasız niteliklerin ham DER'i, saklanan sırayla
     *
     * @internal
     */
    public static function arsivV2Girdisi(array $sd, array $alanlar, array $onceki): string
    {
        $govde = '';

        foreach ($alanlar as $alan) {
            if ($alan['etiket'] !== 0xA1) {
                $govde .= $alan['ham'];
            }
        }

        return $sd['encap'].$sd['sertifikalar'].$sd['iptaller'].$govde.Der::kodla(0xA1, implode('', $onceki));
    }

    /**
     * ATSv2 (id-aa-ets-archiveTimestampV2) doğrulaması. Özet girdisi (TS 101 733 §6.4.1; gerçek bir EYP
     * mührü üzerinde doğrulanmış okuma, docs/cades-standards.md §8):
     *   encapContentInfo (TLV) ‖ certificates [0] (TLV, saklandığı gibi) ‖ crls [1] (varsa) ‖
     *   SignerInfo alanları sırayla (dış SEQUENCE başlığı YOK; imza değeri dahil) ‖
     *   bu damgadan ÖNCEKİ imzasız niteliklerle yeniden kodlanmış [1] (etiket 0xA1).
     * Eşleşmeme `gecersiz` değil `mevcut` döner: tek gerçek örnekle doğrulanmış bir okuma olduğundan.
     *
     * @param  list<array{etiket: int, ham: string, icerik: string}>  $alanlar  SignerInfo alanları
     * @param  list<array{0: string, 1: string}>  $imzasizHam  [oid, ham nitelik] sırayla
     * @param  array{encap: string, sertifikalar: string, iptaller: string}  $sd
     * @return array{0: string, 1: list<string>}
     */
    private static function arsivV2(array $alanlar, array $imzasizHam, array $sd, ?SertifikaDenetleyici $denetleyici): array
    {
        $onceki = [];
        $sonZaman = null;
        $not = [];

        foreach ($imzasizHam as [$oid, $ham]) {
            if ($oid !== self::OID_ARSIV_V2) {
                $onceki[] = $ham;

                continue;
            }

            try {
                $nitelik = Der::ogeler(Der::tek($ham)['icerik']);
                $deger = Der::ogeler($nitelik[1]['icerik'] ?? '')[0]['ham'] ?? throw new EYazismaException('Arşiv damgası niteliği boş.');
                $bilgi = DamgaBilgisi::coz($deger);
            } catch (EYazismaException $e) {
                return ['gecersiz', [...$not, 'Arşiv zaman damgası okunamadı ya da imzası bozuk: '.$e->getMessage()]];
            }

            if (! in_array($bilgi->algoritma, ['sha256', 'sha384', 'sha512'], true)) {
                return ['mevcut', [...$not, "Arşiv damgası desteklenmeyen özet kullanıyor: {$bilgi->algoritma}."]];
            }

            $girdi = self::arsivV2Girdisi($sd, $alanlar, $onceki);

            if (! hash_equals(hash($bilgi->algoritma, $girdi, true), $bilgi->ozet)) {
                return ['mevcut', [...$not, 'ATSv2 özeti beklenen girdiyle eşleşmedi (yorum farkı olabilir): belirsiz.']];
            }

            if ($sonZaman !== null && $bilgi->zaman < $sonZaman) {
                return ['gecersiz', [...$not, 'Arşiv damgaları zaman sırasında değil.']];
            }

            if ($bilgi->sunucu === null || ! str_contains((string) (openssl_x509_parse($bilgi->sunucu->pem)['extensions']['extendedKeyUsage'] ?? ''), 'Time Stamping')) {
                return ['mevcut', [...$not, 'Arşiv damgasında damga sunucusu sertifikası ya da timeStamping EKU yok.']];
            }

            $not = [];

            if ($denetleyici === null) {
                $not = ['Arşiv damgası sunucu sertifikasının zincir güveni ve iptali değerlendirilmedi.'];
            } else {
                [$sunucuSonucu, $sunucuNotu] = self::sunucuDenetle($bilgi, $denetleyici, 'Arşiv zaman damgası');

                if ($sunucuSonucu !== 'gecerli') {
                    return [$sunucuSonucu === 'gecersiz' ? 'gecersiz' : 'mevcut', [$sunucuNotu]];
                }
            }

            $sonZaman = $bilgi->zaman;
            $onceki[] = $ham;
        }

        return ['dogrulandi', $not];
    }
}
