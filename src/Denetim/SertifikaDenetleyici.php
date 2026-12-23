<?php

namespace BahriCanli\EYazisma\Denetim;

use BahriCanli\EYazisma\Ag\AkisHttpIstemci;
use BahriCanli\EYazisma\Cades\Cades;
use BahriCanli\EYazisma\Cades\Der;
use BahriCanli\EYazisma\Cades\Sertifika;
use BahriCanli\EYazisma\Contracts\HttpIstemci;
use BahriCanli\EYazisma\Exceptions\EYazismaException;
use DateTimeImmutable;
use Throwable;

/**
 * Sertifikayı güvenilir köklere kadar zincirler, geçerlilik süresine bakar ve iptal durumunu
 * önce OCSP, ulaşılamazsa CRL ile denetler. Ara sertifikalar imza bloğundan, verilen ek
 * sertifikalardan ya da sertifikadaki "CA Issuers" adresinden alınır.
 *
 * Güvenilir kökler uygulamanın verdiği listedir (örneğin Kamu SM, TÜRKTRUST, E-Tuğra kök
 * sertifikaları); kütüphane kök sertifika taşımaz.
 *
 * Yol denetimi (RFC 5280'in alt kümesi): ara sertifikalarda basicConstraints CA, pathLenConstraint,
 * keyUsage keyCertSign; yaprakta amaca göre keyUsage/EKU; tanınmayan kritik uzantı reddedilir;
 * nameConstraints, policyConstraints, policyMappings ve inhibitAnyPolicy kritikse değerlendirilemez ve
 * sonuç belirsiz olur. Zayıf imza algoritmaları (MD2/MD5/SHA-1) politika izin vermedikçe reddedilir.
 *
 * İptal denetimi yaprak ve her ara sertifika için yapılır (güven çıpası hariç). Delta CRL, dolaylı CRL
 * ve kapsamı kısıtlı CRL desteklenmez; bunlar `belirsiz` raporlanır, hiçbir zaman `geçerli` sayılmaz.
 */
final class SertifikaDenetleyici
{
    private const OCSP_BASIC = '1.3.6.1.5.5.7.48.1.1';

    private const SHA1 = '1.3.14.3.2.26';

    /** @var list<Sertifika> */
    private readonly array $kokler;

    /** @var array<string, string> */
    private array $onbellek = [];

    private readonly HttpIstemci $istemci;

    private readonly SertifikaDenetimPolitikasi $politika;

    /** Tanınan uzantılar; kritik olup burada olmayan her uzantı sertifikayı geçersiz kılar. */
    private const BILINEN_UZANTILAR = [
        '2.5.29.14', '2.5.29.15', '2.5.29.17', '2.5.29.18', '2.5.29.19', '2.5.29.31', '2.5.29.32', '2.5.29.35', '2.5.29.37',
        '1.3.6.1.5.5.7.1.1', '1.3.6.1.5.5.7.1.3', '2.5.29.9', '2.5.29.16',
    ];

    /** Kritik olunca değerlendirilemeyen, ama tanınan uzantılar. */
    private const DESTEKLENMEYEN_UZANTILAR = [
        '2.5.29.30' => 'nameConstraints', '2.5.29.33' => 'policyMappings', '2.5.29.36' => 'policyConstraints', '2.5.29.54' => 'inhibitAnyPolicy',
    ];

    private const ZAYIF_IMZA_OIDLERI = [
        '1.2.840.113549.1.1.2', '1.2.840.113549.1.1.4', '1.2.840.113549.1.1.5', '1.2.840.10045.4.1', '1.2.840.10040.4.3', '1.3.14.3.2.29',
    ];

    /**
     * @param  list<string>  $kokler  güvenilir kök (ve isteğe bağlı ara) sertifikalar, PEM
     */
    public function __construct(array $kokler, ?HttpIstemci $istemci = null, ?SertifikaDenetimPolitikasi $politika = null)
    {
        $this->kokler = array_map(fn (string $pem) => Sertifika::pemden($pem), $kokler);
        $this->istemci = $istemci ?? new AkisHttpIstemci;
        $this->politika = $politika ?? new SertifikaDenetimPolitikasi;
    }

    /**
     * PEM dosyalarının bulunduğu dizinden (".pem", ".crt", ".cer"; DER de olur) kökleri okur.
     */
    public static function dizinden(string $dizin, ?HttpIstemci $istemci = null, ?SertifikaDenetimPolitikasi $politika = null): self
    {
        $kokler = [];

        foreach (glob(rtrim($dizin, '/').'/*.{pem,crt,cer}', GLOB_BRACE) ?: [] as $dosya) {
            $icerik = (string) file_get_contents($dosya);

            if (preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $icerik, $eslesmeler)) {
                array_push($kokler, ...$eslesmeler[0]);
            } elseif ($icerik !== '') {
                $kokler[] = Cades::pem($icerik);
            }
        }

        return new self($kokler, $istemci, $politika);
    }

    public function kokSayisi(): int
    {
        return count($this->kokler);
    }

    /**
     * @param  list<Sertifika>  $araSertifikalar
     */
    public function denetle(Sertifika $sertifika, array $araSertifikalar = [], ?DateTimeImmutable $zaman = null, SertifikaAmaci $amac = SertifikaAmaci::Imza): SertifikaDenetimi
    {
        $zaman ??= new DateTimeImmutable;
        $hatalar = [];

        [$zincir, $zincirGecerli, $zincirHatasi] = $this->zincirle($sertifika, $araSertifikalar);

        if ($zincirHatasi !== null) {
            $hatalar[] = $zincirHatasi;
        }

        [$yolHatalari, $desteklenmeyen] = $this->yolDenetle($zincir, $amac);

        if ($yolHatalari !== []) {
            $zincirGecerli = false;
            array_push($hatalar, ...$yolHatalari);
        }

        $sureGecerli = array_reduce($zincir, fn (bool $sonuc, Sertifika $halka) => $sonuc && $halka->gecerli($zaman), true);
        $iptal = [IptalDurumu::Bilinmiyor, null, null, null];

        if (isset($zincir[1])) {
            $iptal = $this->iptalDurumu($sertifika, $zincir[1], $zaman, $hatalar);
        }

        [$durum, $kaynak, $iptalTarihi, $kanit] = $iptal;

        if ($durum === IptalDurumu::IptalEdildi && $iptalTarihi !== null && $iptalTarihi > $zaman) {
            // İmzadan sonra iptal edilen sertifikayla atılmış imza geçerliliğini korur.
            $durum = IptalDurumu::Gecerli;
        }

        $halkaIptal = $this->araIptalleri($zincir, $zincirGecerli, $zaman, $hatalar);

        return new SertifikaDenetimi($sertifika, $zincir, $zincirGecerli, $sureGecerli, $durum, $kaynak, $iptalTarihi, $zaman, $hatalar, $kanit, $halkaIptal, $desteklenmeyen);
    }

    /**
     * Güven çıpası hariç her ara sertifikanın iptal durumu. Yaprak `denetle()` içinde ayrıca denetlenir.
     *
     * @param  list<Sertifika>  $zincir
     * @param  list<string>  $hatalar
     * @return list<array{ad: string, iptal: IptalDurumu, kaynak: ?string, kanit: ?string, tarih: ?DateTimeImmutable}>
     */
    private function araIptalleri(array $zincir, bool $zincirGecerli, DateTimeImmutable $zaman, array &$hatalar): array
    {
        if (! $this->politika->araIptalZorunlu || ! $zincirGecerli) {
            return [];
        }

        $sonuc = [];

        for ($i = 1; $i < count($zincir) - 1; $i++) {
            $halka = $zincir[$i];

            if ($halka->ocspAdresleri() === [] && $halka->crlAdresleri() === []) {
                $hatalar[] = "{$halka->adSoyad} ara sertifikasında iptal bilgisi adresi (OCSP/CRL) yok.";
                $sonuc[] = ['ad' => $halka->adSoyad, 'iptal' => IptalDurumu::Bilinmiyor, 'kaynak' => null, 'kanit' => null, 'tarih' => null];

                continue;
            }

            [$durum, $kaynak, $tarih, $kanit] = $this->iptalDurumu($halka, $zincir[$i + 1], $zaman, $hatalar);

            if ($durum === IptalDurumu::IptalEdildi && $tarih !== null && $tarih > $zaman) {
                $durum = IptalDurumu::Gecerli;
            }

            $sonuc[] = ['ad' => $halka->adSoyad, 'iptal' => $durum, 'kaynak' => $kaynak, 'kanit' => $kanit, 'tarih' => $tarih];
        }

        return $sonuc;
    }

    /**
     * Yol kuralları. Döner: [kesin hatalar, değerlendirilemeyen kritik uzantılar].
     *
     * @param  list<Sertifika>  $zincir  yapraktan güven çıpasına
     * @return array{0: list<string>, 1: list<string>}
     */
    private function yolDenetle(array $zincir, SertifikaAmaci $amac): array
    {
        $hatalar = [];
        $desteklenmeyen = [];
        $son = count($zincir) - 1;

        foreach ($zincir as $sira => $halka) {
            try {
                $uzantilar = $halka->uzantiListesi();
            } catch (EYazismaException $e) {
                $hatalar[] = "{$halka->adSoyad}: ".$e->getMessage();

                continue;
            }

            foreach ($uzantilar as $oid => $uzanti) {
                if (! $uzanti['kritik'] || in_array($oid, self::BILINEN_UZANTILAR, true)) {
                    continue;
                }

                if (isset(self::DESTEKLENMEYEN_UZANTILAR[$oid])) {
                    $desteklenmeyen[] = "{$halka->adSoyad}: kritik {$this->uzantiAdi($oid)} uzantısı değerlendirilemedi.";
                } else {
                    $hatalar[] = "{$halka->adSoyad}: tanınmayan kritik uzantı ({$oid}).";
                }
            }

            // Güven çıpasının kendi imzası ve algoritması burada sorgulanmaz.
            if ($sira < $son && ! $this->politika->zayifImzaIzinli && in_array($halka->imzaAlgoritmaOid(), self::ZAYIF_IMZA_OIDLERI, true)) {
                $hatalar[] = "{$halka->adSoyad} zayıf bir imza algoritmasıyla (".$halka->imzaAlgoritmaOid().') imzalanmış.';
            }

            if ($sira === 0) {
                array_push($hatalar, ...$this->yaprakKurallari($halka, $amac));

                continue;
            }

            $kisit = $halka->temelKisitlar();

            if ($kisit === null || ! $kisit['ca']) {
                $hatalar[] = "{$halka->adSoyad} sertifika yayınlayamaz (basicConstraints CA değil).";
            } elseif ($kisit['yolUzunlugu'] !== null && $kisit['yolUzunlugu'] < $sira - 1) {
                $hatalar[] = "{$halka->adSoyad} için pathLenConstraint aşıldı.";
            }

            $kullanim = $halka->anahtarKullanimi();

            if ($kullanim !== null && ! $kullanim[5]) {
                $hatalar[] = "{$halka->adSoyad} sertifikasında keyCertSign anahtar kullanımı yok.";
            }

            $eku = $halka->genisletilmisKullanim();

            if ($amac === SertifikaAmaci::ZamanDamgasi && $eku !== null && ! array_intersect($eku, ['2.5.29.37.0', '1.3.6.1.5.5.7.3.8'])) {
                $hatalar[] = "{$halka->adSoyad} ara sertifikasının extendedKeyUsage kısıtı zaman damgasına izin vermiyor.";
            }
        }

        return [$hatalar, array_values(array_unique($desteklenmeyen))];
    }

    /**
     * @return list<string>
     */
    private function yaprakKurallari(Sertifika $yaprak, SertifikaAmaci $amac): array
    {
        $kullanim = $yaprak->anahtarKullanimi();
        $eku = $yaprak->genisletilmisKullanim();
        $hatalar = [];
        $kisit = $yaprak->temelKisitlar();

        if ($kisit !== null && $kisit['ca']) {
            $hatalar[] = "{$yaprak->adSoyad} bir CA sertifikası; son kullanıcı imzası için kullanılamaz.";
        }

        if ($amac === SertifikaAmaci::Imza && $kullanim !== null && ! $kullanim[0] && ! $kullanim[1]) {
            $hatalar[] = "{$yaprak->adSoyad} sertifikasında imza için digitalSignature ya da nonRepudiation anahtar kullanımı yok.";
        }

        if ($amac === SertifikaAmaci::ZamanDamgasi) {
            if ($eku === null || ! in_array('1.3.6.1.5.5.7.3.8', $eku, true)) {
                $hatalar[] = "{$yaprak->adSoyad} sertifikasında timeStamping genişletilmiş anahtar kullanımı yok.";
            }

            if ($kullanim !== null && ! $kullanim[0] && ! $kullanim[1]) {
                $hatalar[] = "{$yaprak->adSoyad} sertifikasında digitalSignature anahtar kullanımı yok.";
            }
        }

        return $hatalar;
    }

    private function uzantiAdi(string $oid): string
    {
        return self::DESTEKLENMEYEN_UZANTILAR[$oid] ?? $oid;
    }

    /**
     * Önce OCSP, ulaşılamazsa ya da "bilinmiyor" derse CRL. Bazı sunucular (arkasındaki düğümler
     * eşzamanlı değilse) aynı sertifika için dönüşümlü "good" ve "unknown" yanıtı verir; bu yüzden
     * "unknown" bir kez yeniden denenir, hâlâ "unknown" ise CRL'e bakılır.
     *
     * @param  list<string>  $hatalar
     * @return array{0: IptalDurumu, 1: ?string, 2: ?DateTimeImmutable, 3: ?string}
     */
    private function iptalDurumu(Sertifika $sertifika, Sertifika $yayinci, DateTimeImmutable $zaman, array &$hatalar): array
    {
        $ocsp = null;

        for ($deneme = 0; $deneme < 2; $deneme++) {
            try {
                $ocsp = $this->ocsp($sertifika, $yayinci);
            } catch (Throwable $hata) {
                $hatalar[] = 'OCSP: '.$hata->getMessage();
                $ocsp = null;

                break;
            }

            if ($ocsp[0] !== IptalDurumu::Bilinmiyor) {
                return $ocsp;
            }
        }

        if ($ocsp !== null) {
            $hatalar[] = 'OCSP: sunucu sertifika için "bilinmiyor" yanıtı verdi.';
        }

        try {
            return $this->crl($sertifika, $yayinci, $zaman);
        } catch (Throwable $hata) {
            $hatalar[] = 'CRL: '.$hata->getMessage();
        }

        return $ocsp ?? [IptalDurumu::Bilinmiyor, null, null, null];
    }

    /**
     * @param  list<Sertifika>  $araSertifikalar
     * @return array{0: list<Sertifika>, 1: bool, 2: ?string}
     */
    private function zincirle(Sertifika $sertifika, array $araSertifikalar): array
    {
        $zincir = [$sertifika];
        $halka = $sertifika;

        for ($derinlik = 0; $derinlik < 8; $derinlik++) {
            foreach ($this->kokler as $kok) {
                if ($kok->konuDer() === $halka->yayinciDer() && $this->imzaladi($kok, $halka)) {
                    if ($kok->der() !== $halka->der()) {
                        $zincir[] = $kok;
                    }

                    return [$zincir, true, null];
                }
            }

            if ($halka->kendindenImzali()) {
                return [$zincir, false, $halka->adSoyad.' güvenilir kökler arasında değil.'];
            }

            $yayinci = $this->yayinciBul($halka, $araSertifikalar);

            if ($yayinci === null) {
                return [$zincir, false, $halka->adSoyad.' sertifikasının yayıncısı bulunamadı.'];
            }

            $zincir[] = $halka = $yayinci;
        }

        return [$zincir, false, 'Sertifika zinciri çok uzun.'];
    }

    /**
     * @param  list<Sertifika>  $araSertifikalar
     */
    private function yayinciBul(Sertifika $halka, array $araSertifikalar): ?Sertifika
    {
        foreach ($araSertifikalar as $aday) {
            if ($aday->konuDer() === $halka->yayinciDer() && $this->imzaladi($aday, $halka)) {
                return $aday;
            }
        }

        foreach ($halka->yayinciAdresleri() as $adres) {
            try {
                $icerik = $this->getir($adres);
                $pemler = preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $icerik, $eslesmeler) ? $eslesmeler[0] : [Cades::pem($icerik)];

                foreach ($pemler as $pem) {
                    $aday = Sertifika::pemden($pem);

                    if ($aday->konuDer() === $halka->yayinciDer() && $this->imzaladi($aday, $halka)) {
                        return $aday;
                    }
                }
            } catch (Throwable) {
                continue;
            }
        }

        return null;
    }

    private function imzaladi(Sertifika $yayinci, Sertifika $sertifika): bool
    {
        $sonuc = openssl_x509_verify($sertifika->pem, $yayinci->pem);

        while (openssl_error_string() !== false);

        return $sonuc === 1;
    }

    /**
     * @return array{0: IptalDurumu, 1: string, 2: ?DateTimeImmutable, 3: string}
     */
    private function ocsp(Sertifika $sertifika, Sertifika $yayinci): array
    {
        $adres = $sertifika->ocspAdresleri()[0] ?? throw new EYazismaException('sertifikada OCSP adresi yok.');

        $sertifikaKimligi = Der::kodla(0x30,
            Der::kodla(0x30, Der::oid(self::SHA1).Der::kodla(0x05, ''))
            .Der::kodla(0x04, sha1($sertifika->yayinciDer(), true))
            .Der::kodla(0x04, sha1($yayinci->acikAnahtarBitleri(), true))
            .Der::kodla(0x02, $sertifika->seriBaytlari()),
        );

        $istek = Der::kodla(0x30, Der::kodla(0x30, Der::kodla(0x30, Der::kodla(0x30, $sertifikaKimligi))));
        $yanit = $this->istemci->gonder($adres, $istek, ['Content-Type' => 'application/ocsp-request', 'Accept' => 'application/ocsp-response']);

        $ogeler = Der::ogeler(Der::tek($yanit)['icerik']);

        if (ord($ogeler[0]['icerik'] ?? "\x01") !== 0 || ! isset($ogeler[1])) {
            throw new EYazismaException('OCSP sunucusu isteği reddetti.');
        }

        $baytlar = Der::ogeler(Der::tek($ogeler[1]['icerik'])['icerik']);

        if (Der::oidCoz($baytlar[0]['ham']) !== self::OCSP_BASIC) {
            throw new EYazismaException('tanınmayan OCSP yanıt türü.');
        }

        $temel = Der::ogeler(Der::tek($baytlar[1]['icerik'])['icerik']);
        [$tbs, $algoritma, $imza] = $temel;
        $imzalayanlar = isset($temel[3]) ? array_map(fn (array $oge) => Sertifika::pemden(Cades::pem($oge['ham'])), Der::ogeler(Der::tek($temel[3]['icerik'])['icerik'])) : [];

        $this->ocspImzasiniDenetle($tbs['ham'], $algoritma['ham'], substr($imza['icerik'], 1), $yayinci, $imzalayanlar);

        $veri = Der::ogeler($tbs['icerik']);

        if ($veri[0]['etiket'] === 0xA0) {
            array_shift($veri);
        }

        foreach (Der::ogeler($veri[2]['icerik']) as $tek) {
            $alanlar = Der::ogeler($tek['icerik']);
            $kimlik = Der::ogeler($alanlar[0]['icerik']);

            if (ltrim($kimlik[3]['icerik'], "\0") !== ltrim($sertifika->seriBaytlari(), "\0")) {
                continue;
            }

            // Seri numarası tek başına yetmez: yanıt bu yayıncının bu sertifikasına ait olmalı.
            if (Der::oidCoz(Der::ogeler($kimlik[0]['icerik'])[0]['ham']) !== self::SHA1
                || ! hash_equals(sha1($sertifika->yayinciDer(), true), $kimlik[1]['icerik'])
                || ! hash_equals(sha1($yayinci->acikAnahtarBitleri(), true), $kimlik[2]['icerik'])) {
                throw new EYazismaException('OCSP yanıtı bu yayıncının sertifikasına ait değil (CertID uyuşmuyor).');
            }

            $simdi = new DateTimeImmutable;
            $sapma = new \DateInterval('PT'.$this->politika->saatSapmasi.'S');

            if ($alanlar[2]['etiket'] !== 0x18) {
                throw new EYazismaException('OCSP yanıtında thisUpdate yok.');
            }

            $buGuncelleme = Der::zaman($alanlar[2]);
            $sonraki = null;

            foreach (array_slice($alanlar, 3) as $alan) {
                if ($alan['etiket'] === 0xA0) {
                    $sonraki = Der::zaman(Der::tek($alan['icerik']));
                }
            }

            if ($buGuncelleme > $simdi->add($sapma)) {
                throw new EYazismaException('OCSP yanıtının thisUpdate zamanı gelecekte.');
            }

            if ($sonraki !== null && $sonraki < $simdi->sub($sapma)) {
                throw new EYazismaException('OCSP yanıtı eskimiş.');
            }

            if ($sonraki === null && $buGuncelleme < $simdi->sub(new \DateInterval('PT'.$this->politika->azamiYas.'S'))) {
                throw new EYazismaException('OCSP yanıtı eskimiş (nextUpdate yok, thisUpdate çok eski).');
            }

            return match ($alanlar[1]['etiket']) {
                0x80 => [IptalDurumu::Gecerli, 'ocsp', null, $yanit],
                0xA1 => [IptalDurumu::IptalEdildi, 'ocsp', Der::zaman(Der::ogeler($alanlar[1]['icerik'])[0]), $yanit],
                default => [IptalDurumu::Bilinmiyor, 'ocsp', null, $yanit],
            };
        }

        throw new EYazismaException('OCSP yanıtı bu sertifikayı içermiyor.');
    }

    /**
     * Yanıtı ya yayıncı ya da yayıncının OCSP için yetkilendirdiği sertifika imzalamış olmalıdır.
     *
     * @param  list<Sertifika>  $imzalayanlar
     */
    private function ocspImzasiniDenetle(string $tbs, string $algoritma, string $imza, Sertifika $yayinci, array $imzalayanlar): void
    {
        $adaylar = [$yayinci];

        foreach ($imzalayanlar as $aday) {
            if ($this->imzaladi($yayinci, $aday) && $aday->gecerli(new DateTimeImmutable) && str_contains((string) (openssl_x509_parse($aday->pem)['extensions']['extendedKeyUsage'] ?? ''), 'OCSP Signing')) {
                $adaylar[] = $aday;
            }
        }

        $ozet = $this->ozetAlgoritmasi($algoritma);

        foreach ($adaylar as $aday) {
            $sonuc = openssl_verify($tbs, $imza, $aday->pem, $ozet);

            while (openssl_error_string() !== false);

            if ($sonuc === 1) {
                return;
            }
        }

        throw new EYazismaException('OCSP yanıtının imzası doğrulanamadı.');
    }

    /**
     * @return array{0: IptalDurumu, 1: string, 2: ?DateTimeImmutable, 3: string}
     */
    private function crl(Sertifika $sertifika, Sertifika $yayinci, DateTimeImmutable $zaman): array
    {
        $adres = $sertifika->crlAdresleri()[0] ?? throw new EYazismaException('sertifikada CRL adresi yok.');
        $crl = $this->getir($adres);

        if (str_contains($crl, '-----BEGIN X509 CRL-----')) {
            $crl = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $crl));
        }

        [$tbs, $algoritma, $imza] = Der::ogeler(Der::tek($crl)['icerik']);
        $sonuc = openssl_verify($tbs['ham'], substr($imza['icerik'], 1), $yayinci->pem, $this->ozetAlgoritmasi($algoritma['ham']));

        while (openssl_error_string() !== false);

        if ($sonuc !== 1) {
            throw new EYazismaException('CRL imzası doğrulanamadı.');
        }

        $alanlar = Der::ogeler($tbs['icerik']);

        if ($alanlar[0]['etiket'] === 0x02) {
            array_shift($alanlar);
        }

        // signature, issuer, thisUpdate, nextUpdate?, revokedCertificates?, [0] crlExtensions?
        if (($alanlar[1]['ham'] ?? null) !== $yayinci->konuDer()) {
            throw new EYazismaException('CRL yayıncısı sertifikanın yayıncısıyla uyuşmuyor.');
        }

        $yayinciKullanimi = $yayinci->anahtarKullanimi();

        if ($yayinciKullanimi !== null && ! $yayinciKullanimi[6]) {
            throw new EYazismaException('CRL yayıncısının sertifikasında cRLSign anahtar kullanımı yok.');
        }

        $this->crlKapsaminiDenetle($sertifika, $alanlar);

        $simdi = new DateTimeImmutable;
        $sapma = new \DateInterval('PT'.$this->politika->saatSapmasi.'S');

        if (Der::zaman($alanlar[2]) > $simdi->add($sapma)) {
            throw new EYazismaException('CRL thisUpdate zamanı gelecekte.');
        }

        $sonraki = isset($alanlar[3]) && in_array($alanlar[3]['etiket'], [0x17, 0x18], true) ? Der::zaman($alanlar[3]) : null;

        if ($sonraki === null) {
            throw new EYazismaException('CRL nextUpdate içermiyor; güncelliği kanıtlanamaz.');
        }

        if ($sonraki < $simdi->sub($sapma)) {
            throw new EYazismaException('CRL eskimiş (nextUpdate geçmiş).');
        }

        $seri = ltrim($sertifika->seriBaytlari(), "\0");

        foreach (array_slice($alanlar, 3) as $alan) {
            if ($alan['etiket'] !== 0x30) {
                continue;
            }

            foreach (Der::ogeler($alan['icerik']) as $kayit) {
                $parcalar = Der::ogeler($kayit['icerik']);

                if (isset($parcalar[2])) {
                    foreach (Der::ogeler($parcalar[2]['icerik']) as $uzanti) {
                        $oid = Der::oidCoz(Der::ogeler($uzanti['icerik'])[0]['ham']);

                        if ($oid === '2.5.29.29') {
                            throw new EYazismaException('dolaylı CRL (certificateIssuer) desteklenmiyor.');
                        }
                    }
                }

                if (ltrim($parcalar[0]['icerik'], "\0") === $seri) {
                    return [IptalDurumu::IptalEdildi, 'crl', Der::zaman($parcalar[1]), $crl];
                }
            }
        }

        return [IptalDurumu::Gecerli, 'crl', null, $crl];
    }

    /**
     * Delta CRL, dolaylı CRL, kapsamı kısıtlı CRL ve tanınmayan kritik CRL uzantılarını reddeder: bu
     * durumlarda "iptal edilmemiş" sonucu kanıtlanamaz, çağıran `bilinmiyor` raporlar.
     *
     * @param  list<array{etiket: int, ham: string, icerik: string}>  $alanlar
     */
    private function crlKapsaminiDenetle(Sertifika $sertifika, array $alanlar): void
    {
        $noktalar = $sertifika->uzantiListesi()['2.5.29.31']['deger'] ?? null;

        foreach ($noktalar === null ? [] : Der::ogeler(Der::tek($noktalar)['icerik']) as $nokta) {
            foreach (Der::ogeler($nokta['icerik']) as $alan) {
                // [1] reasons, [2] cRLIssuer: kısmi ya da dolaylı CRL anlamına gelir.
                if (in_array($alan['etiket'], [0x81, 0xA2], true)) {
                    throw new EYazismaException('sertifikanın CRL dağıtım noktası reasons/cRLIssuer içeriyor (dolaylı ya da kısmi CRL), desteklenmiyor.');
                }
            }
        }

        foreach ($alanlar as $alan) {
            if ($alan['etiket'] !== 0xA0) {
                continue;
            }

            foreach (Der::ogeler(Der::tek($alan['icerik'])['icerik']) as $uzanti) {
                $parcalar = Der::ogeler($uzanti['icerik']);
                $oid = Der::oidCoz($parcalar[0]['ham']);
                $kritik = ($parcalar[1]['etiket'] ?? 0) === 0x01 && $parcalar[1]['icerik'] !== "\x00";

                if ($oid === '2.5.29.27') {
                    throw new EYazismaException('delta CRL desteklenmiyor.');
                }

                if ($oid === '2.5.29.28') {
                    $this->crlDagitimKapsami($sertifika, Der::tek(end($parcalar)['icerik']));
                } elseif ($kritik && ! in_array($oid, ['2.5.29.20', '2.5.29.35', '2.5.29.18'], true)) {
                    throw new EYazismaException("tanınmayan kritik CRL uzantısı ($oid).");
                }
            }
        }
    }

    /**
     * IssuingDistributionPoint: yalnız "kullanıcı sertifikaları" ya da "CA sertifikaları" kapsamı ve
     * dağıtım noktası adı kabul edilir; dolaylı, nedene göre bölünmüş ve nitelik sertifikası CRL'leri değil.
     *
     * @param  array{etiket: int, ham: string, icerik: string}  $idp
     */
    private function crlDagitimKapsami(Sertifika $sertifika, array $idp): void
    {
        $ca = $sertifika->temelKisitlar()['ca'] ?? false;

        foreach (Der::ogeler($idp['icerik']) as $alan) {
            $dolu = $alan['icerik'] !== "\x00";

            switch ($alan['etiket']) {
                case 0x81: // onlyContainsUserCerts
                    if ($dolu && $ca) {
                        throw new EYazismaException('CRL yalnız kullanıcı sertifikalarını kapsıyor; CA sertifikası için geçerli değil.');
                    }

                    break;
                case 0x82: // onlyContainsCACerts
                    if ($dolu && ! $ca) {
                        throw new EYazismaException('CRL yalnız CA sertifikalarını kapsıyor; bu sertifika için geçerli değil.');
                    }

                    break;
                case 0xA0: // distributionPoint
                    break;
                default: // onlySomeReasons, indirectCRL, onlyContainsAttributeCerts
                    if ($alan['etiket'] === 0x84 && ! $dolu) {
                        break;
                    }

                    throw new EYazismaException('kapsamı kısıtlı CRL (dolaylı, nedene göre ya da nitelik sertifikası) desteklenmiyor.');
            }
        }
    }

    private function ozetAlgoritmasi(string $algoritmaKimligi): int|string
    {
        $oid = Der::oidCoz(Der::ogeler(Der::tek($algoritmaKimligi)['icerik'])[0]['ham']);

        if (! $this->politika->zayifImzaIzinli && in_array($oid, self::ZAYIF_IMZA_OIDLERI, true)) {
            throw new EYazismaException("zayıf imza algoritması ($oid) kabul edilmiyor.");
        }

        return match ($oid) {
            '1.2.840.113549.1.1.5', '1.2.840.10045.4.1' => OPENSSL_ALGO_SHA1,
            '1.2.840.113549.1.1.11', '1.2.840.10045.4.3.2' => OPENSSL_ALGO_SHA256,
            '1.2.840.113549.1.1.12', '1.2.840.10045.4.3.3' => OPENSSL_ALGO_SHA384,
            '1.2.840.113549.1.1.13', '1.2.840.10045.4.3.4' => OPENSSL_ALGO_SHA512,
            default => throw new EYazismaException("desteklenmeyen imza algoritması ($oid)."),
        };
    }

    private function getir(string $adres): string
    {
        return $this->onbellek[$adres] ??= $this->istemci->getir($adres);
    }
}
