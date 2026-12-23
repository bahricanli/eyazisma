<?php

namespace BahriCanli\EYazisma\Cades;

use BahriCanli\EYazisma\Enums\ImzaAlgoritmasi;
use BahriCanli\EYazisma\Enums\ImzaGirdisi;
use BahriCanli\EYazisma\Exceptions\EYazismaException;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * İki aşamalı CAdES-BES / EPES üretimi: `hazirla()` imzalanacak veriyi çıkarır, imza değeri dışarıda
 * (yerel anahtar, HSM, mobil imza uygulaması vb.) üretilir, `tamamla()` CMS SignedData'yı kurar.
 *
 * Üretilen profil CAdES-BES'tir; `ImzaPolitikasi` verilirse CAdES-EPES. Zaman damgası ve uzun dönem
 * nitelikleri sonraki profil yükseltmelerinin işidir. Algoritmalar `ImzaAlgoritmasi` ile sınırlıdır
 * (SHA-1 yok); RSA anahtarı en az 2048, EC anahtarı en az 256 bit olmalıdır (BTK Tebliği Madde 6).
 *
 * `tamamla()` imza değerini kabul etmeden önce kriptografik olarak doğrular ve yapıyı OpenSSL CMS ile ikinci
 * kez sınar. Bu yapısal ve matematiksel doğruluktur; sertifika zinciri, iptal ve profil uygunluğu
 * `Denetim` sınıflarının işidir.
 */
final class CadesOlusturucu
{
    /**
     * @param  list<Sertifika>  $zincir  imzacı sertifikasının ardına eklenecek ara sertifikalar
     */
    public static function hazirla(
        string $icerik,
        Sertifika $sertifika,
        ImzaAlgoritmasi $algoritma,
        ?ImzaPolitikasi $politika = null,
        array $zincir = [],
        ?DateTimeInterface $imzaZamani = null,
        bool $ayrik = false,
        ImzaGirdisi $girdi = ImzaGirdisi::HamVeri,
    ): CadesHazirlik {
        self::anahtariDenetle($sertifika, $algoritma);

        $zaman = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', ($imzaZamani ?? new DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s'), new \DateTimeZone('UTC'));

        if (! $sertifika->gecerli($zaman)) {
            throw new EYazismaException('İmzacı sertifikası imza zamanında geçerli değil.');
        }

        foreach ($zincir as $ara) {
            if (! $ara instanceof Sertifika) {
                throw new EYazismaException('Sertifika zinciri Sertifika nesnelerinden oluşmalı.');
            }
        }

        return new CadesHazirlik(
            $icerik,
            $ayrik,
            $girdi,
            $algoritma,
            $sertifika,
            array_values($zincir),
            $politika,
            $zaman,
            ImzaNitelikleri::olustur(hash($algoritma->ozet(), $icerik, true), $sertifika, $algoritma, $zaman, $politika),
        );
    }

    /**
     * İmza değerini doğrulayıp CAdES-BES / EPES SignedData (DER ContentInfo) döndürür.
     *
     * @param  string  $imzaDegeri  RSA: ham imza; ECDSA: DER Ecdsa-Sig-Value
     */
    public static function tamamla(CadesHazirlik $hazirlik, string $imzaDegeri): string
    {
        $beklenen = ImzaNitelikleri::olustur(
            hash($hazirlik->algoritma->ozet(), $hazirlik->icerik, true),
            $hazirlik->sertifika,
            $hazirlik->algoritma,
            $hazirlik->imzaZamani,
            $hazirlik->politika,
        );

        if (! hash_equals($beklenen, $hazirlik->imzaliNitelikler)) {
            throw new EYazismaException('Hazırlık nesnesi tutarsız: imzalı nitelikler içerikle, sertifikayla ya da politikayla uyuşmuyor.');
        }

        self::imzaDegerinidenetle($hazirlik, $imzaDegeri);

        $imzaci = Der::dizi(
            Der::kodla(0x02, "\x01"),
            Der::dizi($hazirlik->sertifika->yayinciDer(), Der::kodla(0x02, $hazirlik->sertifika->seriBaytlari())),
            $hazirlik->algoritma->ozetAlgoritmaTanimi(),
            ImzaNitelikleri::signerInfoIcin($hazirlik->imzaliNitelikler),
            $hazirlik->algoritma->imzaAlgoritmaTanimi(),
            Der::oktet($imzaDegeri),
        );

        $icerikBilgisi = Der::dizi(Der::oid(ImzaNitelikleri::VERI), ...($hazirlik->ayrik ? [] : [Der::kodla(0xA0, Der::oktet($hazirlik->icerik))]));

        $cades = Cades::kur([
            'surum' => 1,
            'ozetAlgoritmalari' => [$hazirlik->algoritma->ozetAlgoritmaTanimi()],
            'icerik' => $icerikBilgisi,
            'sertifikalar' => array_map(fn (Sertifika $s) => $s->der(), [$hazirlik->sertifika, ...$hazirlik->zincir]),
            'iptaller' => [],
            'imzacilar' => [$imzaci],
        ]);

        // İkinci, bağımsız sınama: OpenSSL CMS yapıyı ve imzayı ayrıca doğrular (yalnız tümleşik imza için).
        if (! $hazirlik->ayrik) {
            ['icerik' => $dogrulanan] = Cades::ac($cades);

            if ($dogrulanan !== $hazirlik->icerik) {
                throw new EYazismaException('Üretilen imza, hazırlıktaki içerikle uyuşmuyor.');
            }
        }

        return $cades;
    }

    private static function anahtariDenetle(Sertifika $sertifika, ImzaAlgoritmasi $algoritma): void
    {
        $anahtar = openssl_pkey_get_public($sertifika->pem);
        $bilgi = $anahtar === false ? false : openssl_pkey_get_details($anahtar);

        if ($bilgi === false) {
            throw new EYazismaException('İmzacı sertifikasının açık anahtarı okunamadı.');
        }

        $tur = $algoritma->tur();

        if ($tur === 'ecdsa') {
            if ($bilgi['type'] !== OPENSSL_KEYTYPE_EC) {
                throw new EYazismaException('ECDSA algoritması için sertifikada EC anahtarı gerekir.');
            }

            if ($bilgi['bits'] < 256) {
                throw new EYazismaException('EC anahtarı en az 256 bit olmalı.');
            }

            return;
        }

        if ($bilgi['type'] !== OPENSSL_KEYTYPE_RSA) {
            throw new EYazismaException('RSA algoritması için sertifikada RSA anahtarı gerekir.');
        }

        if ($bilgi['bits'] < 2048) {
            throw new EYazismaException('RSA anahtarı en az 2048 bit olmalı.');
        }
    }

    private static function imzaDegerinidenetle(CadesHazirlik $hazirlik, string $imzaDegeri): void
    {
        $tur = $hazirlik->algoritma->tur();

        if ($tur === 'pss') {
            // PHP openssl_verify RSA-PSS'i doğrulayamaz; tümleşik imzada OpenSSL CMS sınaması tamamla() sonunda yapılır.
            if ($hazirlik->ayrik) {
                throw new EYazismaException('Ayrık RSA-PSS imzası bu çalışma zamanında doğrulanamıyor; tümleşik imza kullanın.');
            }

            return;
        }

        if ($tur === 'ecdsa') {
            $yapi = Der::tek($imzaDegeri);
            $parcalar = $yapi['etiket'] === 0x30 ? Der::ogeler($yapi['icerik']) : [];

            if (count($parcalar) !== 2 || $parcalar[0]['etiket'] !== 0x02 || $parcalar[1]['etiket'] !== 0x02) {
                throw new EYazismaException('ECDSA imzası DER Ecdsa-Sig-Value olmalı (ham r‖s için Der::ecdsaHamdanDer() kullanın).');
            }
        }

        $anahtar = openssl_pkey_get_public($hazirlik->sertifika->pem);
        $sonuc = openssl_verify($hazirlik->imzaliNitelikler, $imzaDegeri, $anahtar, $hazirlik->algoritma->ozet());

        while (openssl_error_string() !== false);

        if ($sonuc !== 1) {
            throw new EYazismaException('İmza değeri bu hazırlık ve sertifikayla doğrulanamadı.');
        }
    }
}
