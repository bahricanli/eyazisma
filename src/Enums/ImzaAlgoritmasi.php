<?php

namespace BahriCanli\EYazisma\Enums;

use BahriCanli\EYazisma\Cades\Der;

/**
 * CAdES imzası üretiminde izinli imza ve özet algoritması çiftleri.
 *
 * Kapsam BTK Tebliği Madde 6'ya göre SHA-2 ailesi ile sınırlıdır; SHA-1 yoktur. RSA için PKCS#1 v1.5 ve
 * RSA-PSS, EC için ECDSA desteklenir. SHA-3 çiftleri desteklenmez (çalışma zamanı ve doğrulayıcı
 * desteği doğrulanmadı).
 */
enum ImzaAlgoritmasi: string
{
    case RsaSha256 = 'rsa-sha256';
    case RsaSha384 = 'rsa-sha384';
    case RsaSha512 = 'rsa-sha512';
    case RsaPssSha256 = 'rsa-pss-sha256';
    case RsaPssSha384 = 'rsa-pss-sha384';
    case RsaPssSha512 = 'rsa-pss-sha512';
    case EcdsaSha256 = 'ecdsa-sha256';
    case EcdsaSha384 = 'ecdsa-sha384';
    case EcdsaSha512 = 'ecdsa-sha512';

    /** PHP hash() adı. */
    public function ozet(): string
    {
        return match ($this) {
            self::RsaSha256, self::RsaPssSha256, self::EcdsaSha256 => 'sha256',
            self::RsaSha384, self::RsaPssSha384, self::EcdsaSha384 => 'sha384',
            self::RsaSha512, self::RsaPssSha512, self::EcdsaSha512 => 'sha512',
        };
    }

    public function ozetUzunlugu(): int
    {
        return match ($this->ozet()) {
            'sha256' => 32,
            'sha384' => 48,
            'sha512' => 64,
        };
    }

    /** "rsa", "pss" ya da "ecdsa". */
    public function tur(): string
    {
        return match ($this) {
            self::RsaSha256, self::RsaSha384, self::RsaSha512 => 'rsa',
            self::RsaPssSha256, self::RsaPssSha384, self::RsaPssSha512 => 'pss',
            self::EcdsaSha256, self::EcdsaSha384, self::EcdsaSha512 => 'ecdsa',
        };
    }

    public static function ozetOid(string $ozet): string
    {
        return match ($ozet) {
            'sha256' => '2.16.840.1.101.3.4.2.1',
            'sha384' => '2.16.840.1.101.3.4.2.2',
            'sha512' => '2.16.840.1.101.3.4.2.3',
            default => throw new \InvalidArgumentException("Desteklenmeyen özet algoritması: {$ozet}"),
        };
    }

    /**
     * Özet algoritmasının AlgorithmIdentifier kodlaması (RFC 5754: parametre yok).
     */
    public static function ozetTanimi(string $ozet): string
    {
        return Der::dizi(Der::oid(self::ozetOid($ozet)));
    }

    /**
     * SignerInfo.digestAlgorithm.
     */
    public function ozetAlgoritmaTanimi(): string
    {
        return self::ozetTanimi($this->ozet());
    }

    /**
     * SignerInfo.signatureAlgorithm.
     */
    public function imzaAlgoritmaTanimi(): string
    {
        $oid = match ($this) {
            self::RsaSha256 => '1.2.840.113549.1.1.11',
            self::RsaSha384 => '1.2.840.113549.1.1.12',
            self::RsaSha512 => '1.2.840.113549.1.1.13',
            self::EcdsaSha256 => '1.2.840.10045.4.3.2',
            self::EcdsaSha384 => '1.2.840.10045.4.3.3',
            self::EcdsaSha512 => '1.2.840.10045.4.3.4',
            default => '1.2.840.113549.1.1.10',
        };

        return match ($this->tur()) {
            'rsa' => Der::dizi(Der::oid($oid), Der::bos()),
            'ecdsa' => Der::dizi(Der::oid($oid)),
            'pss' => Der::dizi(Der::oid($oid), $this->pssParametreleri()),
        };
    }

    /**
     * RFC 4055 RSASSA-PSS-params: özet, MGF1 (aynı özet) ve tuz uzunluğu = özet uzunluğu.
     */
    private function pssParametreleri(): string
    {
        $ozet = Der::dizi(Der::oid(self::ozetOid($this->ozet())), Der::bos());
        $mgf = Der::dizi(Der::oid('1.2.840.113549.1.1.8'), $ozet);

        return Der::dizi(
            Der::kodla(0xA0, $ozet),
            Der::kodla(0xA1, $mgf),
            Der::kodla(0xA2, Der::tamsayi(chr($this->ozetUzunlugu()))),
        );
    }
}
