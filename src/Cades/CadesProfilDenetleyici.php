<?php

namespace BahriCanli\EYazisma\Cades;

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
     * @return list<ImzaciProfili> imza bloğundaki sıraya göre
     */
    public static function incele(string $cades): array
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

        return array_map(
            fn (string $imzaci) => self::imzaciyiIncele($imzaci, $tumSertifikalar, $ayrik, $imzaGecerli),
            $parca['imzacilar'],
        );
    }

    /**
     * @param  list<string>  $tumSertifikalar
     */
    private static function imzaciyiIncele(string $imzaci, array $tumSertifikalar, bool $ayrik, ?bool $imzaGecerli): ImzaciProfili
    {
        $alanlar = Der::ogeler(Der::tek($imzaci)['icerik']);
        $imzali = [];
        $imzasiz = [];
        $imzaDegeri = null;

        foreach (array_slice($alanlar, 3) as $alan) {
            if ($alan['etiket'] === 0xA0) {
                $imzali = self::nitelikler($alan['icerik']);
            } elseif ($alan['etiket'] === 0xA1) {
                $imzasiz = self::nitelikler($alan['icerik']);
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
            [$durum['t'], $not] = self::imzaDamgasi($imzasiz[self::OID_ZAMAN_DAMGASI], $imzaDegeri);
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

        // A
        foreach ([self::OID_ARSIV_V2 => 'ATSv2', self::OID_ARSIV_V3 => 'ATSv3'] as $oid => $ad) {
            if (isset($imzasiz[$oid])) {
                $durum['a'] = 'mevcut';
                $bulgu[] = "Arşiv zaman damgası ({$ad}) var; doğrulaması henüz uygulanmadı (belirsiz).";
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
    private static function imzaDamgasi(string $damga, ?string $imzaDegeri): array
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

        $not = ['Damga sunucusu sertifikasının zincir güveni ve iptali bu denetimde değerlendirilmedi.'];

        if ($bilgi->sunucu === null) {
            return ['mevcut', [...$not, 'Damga belirtecinde damga sunucusu sertifikası yok; EKU denetlenemedi.']];
        }

        $eku = (string) (openssl_x509_parse($bilgi->sunucu->pem)['extensions']['extendedKeyUsage'] ?? '');

        if (! str_contains($eku, 'Time Stamping')) {
            return ['gecersiz', [...$not, 'Damga sunucusu sertifikasında timeStamping genişletilmiş anahtar kullanımı yok.']];
        }

        return ['dogrulandi', $not];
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
}
