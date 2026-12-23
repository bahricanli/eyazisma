<?php

namespace BahriCanli\EYazisma\Cades;

use BahriCanli\EYazisma\Exceptions\EYazismaException;
use DateTimeImmutable;

/**
 * Ham bir OCSP yanıtı ya da CRL'den CAdES-C/X Long için gereken parçaları çıkarır: `revocationValues` içine
 * girecek DER değeri (BasicOCSPResponse ya da CertificateList), başvurudaki kimlik bilgisi ve üretim zamanı.
 * İmza doğrulaması burada yapılmaz; kanıtı `SertifikaDenetleyici` zaten denetlemiştir.
 */
final class IptalKaniti
{
    private const OCSP_BASIC = '1.3.6.1.5.5.7.48.1.1';

    /**
     * @param  string  $tur  'ocsp' ya da 'crl'
     * @param  string  $deger  OCSP için BasicOCSPResponse, CRL için CertificateList (DER)
     * @param  string  $kimlik  OCSP: ResponderID (ham, [1] byName ya da [2] byKey); CRL: CrlIdentifier (DER SEQUENCE)
     * @param  string  $zamanDer  OCSP: producedAt (GeneralizedTime TLV); CRL: kullanılmaz
     * @param  DateTimeImmutable  $zaman  OCSP: producedAt; CRL: thisUpdate
     */
    private function __construct(
        public readonly string $tur,
        public readonly string $deger,
        public readonly string $kimlik,
        public readonly string $zamanDer,
        public readonly DateTimeImmutable $zaman,
    ) {
    }

    public static function coz(string $tur, string $ham): self
    {
        return match ($tur) {
            'ocsp' => self::ocsp($ham),
            'crl' => self::crl($ham),
            default => throw new EYazismaException("Bilinmeyen iptal kanıtı türü: $tur"),
        };
    }

    private static function ocsp(string $yanit): self
    {
        $ogeler = Der::ogeler(Der::tek($yanit)['icerik']);

        if (! isset($ogeler[1]) || $ogeler[1]['etiket'] !== 0xA0) {
            throw new EYazismaException('OCSP yanıtı responseBytes içermiyor.');
        }

        $baytlar = Der::ogeler(Der::tek($ogeler[1]['icerik'])['icerik']);

        if (Der::oidCoz($baytlar[0]['ham']) !== self::OCSP_BASIC) {
            throw new EYazismaException('Tanınmayan OCSP yanıt türü.');
        }

        $temel = Der::tek($baytlar[1]['icerik']);
        $tbs = Der::ogeler(Der::ogeler($temel['icerik'])[0]['icerik']);

        if ($tbs[0]['etiket'] === 0xA0) {
            array_shift($tbs);
        }

        $zaman = $tbs[1] ?? null;

        if ($zaman === null || $zaman['etiket'] !== 0x18) {
            throw new EYazismaException('OCSP yanıtında producedAt yok.');
        }

        return new self('ocsp', $temel['ham'], $tbs[0]['ham'], $zaman['ham'], Der::zaman($zaman));
    }

    private static function crl(string $crl): self
    {
        if (str_contains($crl, '-----BEGIN X509 CRL-----')) {
            $crl = (string) base64_decode((string) preg_replace('/-----[^-]+-----|\s+/', '', $crl));
        }

        $liste = Der::tek($crl);
        $tbs = Der::ogeler(Der::ogeler($liste['icerik'])[0]['icerik']);

        if ($tbs[0]['etiket'] === 0x02) {
            array_shift($tbs);
        }

        // signature, issuer, thisUpdate
        $bu = $tbs[2] ?? null;

        if ($bu === null || ! in_array($bu['etiket'], [0x17, 0x18], true)) {
            throw new EYazismaException('CRL thisUpdate alanı okunamadı.');
        }

        $numara = '';

        foreach ($tbs as $alan) {
            if ($alan['etiket'] !== 0xA0) {
                continue;
            }

            foreach (Der::ogeler(Der::tek($alan['icerik'])['icerik']) as $uzanti) {
                $parcalar = Der::ogeler($uzanti['icerik']);

                if (Der::oidCoz($parcalar[0]['ham']) === '2.5.29.20') {
                    $numara = Der::tek(end($parcalar)['icerik'])['ham'];
                }
            }
        }

        // CrlIdentifier ::= SEQUENCE { crlissuer Name, crlIssuedTime UTCTime, crlNumber INTEGER OPTIONAL }
        $kimlik = Der::dizi($tbs[1]['ham'], Der::zamanKodla(Der::zaman($bu)).$numara);

        return new self('crl', $liste['ham'], $kimlik, '', Der::zaman($bu));
    }
}
