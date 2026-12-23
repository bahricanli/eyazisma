<?php

namespace BahriCanli\EYazisma\Tests\Unit;

use BahriCanli\EYazisma\Cades\CadesOlusturucu;
use BahriCanli\EYazisma\Cades\Sertifika;
use BahriCanli\EYazisma\Cades\YerelAnahtarImzalayici;
use BahriCanli\EYazisma\Enums\ImzaAlgoritmasi;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Go imza köprüsüyle (bahricanli/eyazisma-imza) ortak test vektörü. Aynı anahtar, sertifika, içerik ve imza
 * zamanı iki tarafta da kullanılır; RSA PKCS#1 v1.5 belirleyici olduğundan iki taraf aynı baytları üretmelidir.
 * `tests/Fixtures/ortak-bes` dosyaları köprü deposunda `internal/cades/testdata/ortak-bes` altında birebir
 * aynıdır; birini değiştirirseniz ötekini de değiştirin. Anahtar yalnız sınama içindir.
 */
final class OrtakBesVektoruTest extends TestCase
{
    public function test_bes_imzasi_kopru_ile_bayt_bayt_aynidir(): void
    {
        $d = __DIR__.'/../Fixtures/ortak-bes/';
        $sertifika = Sertifika::pemden((string) file_get_contents($d.'sertifika.pem'));

        $hazirlik = CadesOlusturucu::hazirla(
            (string) file_get_contents($d.'icerik.txt'),
            $sertifika,
            ImzaAlgoritmasi::RsaSha256,
            null,
            [],
            new DateTimeImmutable('2027-01-01T00:00:00Z'),
        );

        $cades = CadesOlusturucu::tamamla($hazirlik, (new YerelAnahtarImzalayici((string) file_get_contents($d.'anahtar.pem')))->imzala($hazirlik));

        $this->assertSame(
            bin2hex((string) file_get_contents($d.'beklenen-bes.der')),
            bin2hex($cades),
            'BES imzası köprünün ürettiğinden farklı.',
        );
    }
}
