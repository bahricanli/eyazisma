<?php

namespace BahriCanli\EYazisma\Tests\Unit;

use BahriCanli\EYazisma\Ag\AkisHttpIstemci;
use BahriCanli\EYazisma\Exceptions\EYazismaException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HttpIstemciTest extends TestCase
{
    /** @var resource|null */
    private static $surec = null;

    private static int $port = 0;

    private static string $dizin = '';

    public static function setUpBeforeClass(): void
    {
        if (! function_exists('proc_open')) {
            return;
        }

        self::$dizin = sys_get_temp_dir().'/eyazisma-http-'.bin2hex(random_bytes(4));
        mkdir(self::$dizin);
        file_put_contents(self::$dizin.'/yonlendirici.php', <<<'PHP'
            <?php
            $yol = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
            if ($yol === '/tamam') { echo 'merhaba'; return; }
            if ($yol === '/buyuk') { echo str_repeat('x', 2000); return; }
            if ($yol === '/dongu') { header('Location: /dongu', true, 302); return; }
            if ($yol === '/gecis') { header('Location: /tamam', true, 302); return; }
            if ($yol === '/metadata') { header('Location: http://169.254.169.254/latest/meta-data/', true, 302); return; }
            if ($yol === '/yanki') { echo $_SERVER['REQUEST_METHOD'].':'.file_get_contents('php://input'); return; }
            if ($yol === '/hata') { http_response_code(500); echo 'x'; return; }
            http_response_code(404);
            PHP);

        for ($deneme = 0; $deneme < 20 && self::$surec === null; $deneme++) {
            self::$port = random_int(20000, 60000);
            $surec = proc_open([PHP_BINARY, '-S', '127.0.0.1:'.self::$port, '-t', self::$dizin, self::$dizin.'/yonlendirici.php'], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $borular);

            if (! is_resource($surec)) {
                continue;
            }

            for ($i = 0; $i < 50; $i++) {
                $soket = @fsockopen('127.0.0.1', self::$port, $hn, $hs, 0.2);

                if ($soket !== false) {
                    fclose($soket);
                    self::$surec = $surec;

                    return;
                }

                usleep(100_000);
            }

            proc_terminate($surec);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$surec !== null) {
            proc_terminate(self::$surec);
            proc_close(self::$surec);
        }

        if (self::$dizin !== '' && is_dir(self::$dizin)) {
            array_map('unlink', glob(self::$dizin.'/*') ?: []);
            @rmdir(self::$dizin);
        }
    }

    private function yerel(string $yol = ''): string
    {
        if (self::$surec === null) {
            $this->markTestSkipped('Yerel sınama sunucusu başlatılamadı.');
        }

        return 'http://127.0.0.1:'.self::$port.$yol;
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function adresler(): array
    {
        return [
            'genel IPv4' => ['93.184.216.34', true],
            'loopback' => ['127.0.0.1', false],
            'özel 10/8' => ['10.1.2.3', false],
            'özel 172.16/12' => ['172.20.0.1', false],
            'özel 192.168/16' => ['192.168.1.1', false],
            'bağlantı-yerel / metadata' => ['169.254.169.254', false],
            'CGNAT' => ['100.64.0.1', false],
            'sıfır ağ' => ['0.0.0.0', false],
            'ayrılmış 240/4' => ['240.0.0.1', false],
            'IPv6 loopback' => ['::1', false],
            'IPv6 ULA' => ['fc00::1', false],
            'IPv6 bağlantı-yerel' => ['fe80::1', false],
            'IPv4-eşlenmiş loopback' => ['::ffff:127.0.0.1', false],
            'IPv4-eşlenmiş genel' => ['::ffff:93.184.216.34', true],
            '6to4 gömülü özel' => ['2002:c0a8:0101::1', false],
            'NAT64 gömülü metadata' => ['64:ff9b::a9fe:a9fe', false],
            'genel IPv6' => ['2606:2800:220:1:248:1893:25c8:1946', true],
            'bozuk' => ['not-an-ip', false],
        ];
    }

    #[DataProvider('adresler')]
    public function test_public_address_classification(string $ip, bool $genel): void
    {
        $this->assertSame($genel, AkisHttpIstemci::genelAdres($ip), $ip);
    }

    public function test_loopback_server_is_refused_by_default(): void
    {
        $this->expectException(EYazismaException::class);
        $this->expectExceptionMessage('genel olmayan');

        (new AkisHttpIstemci)->getir($this->yerel('/tamam'));
    }

    public function test_literal_metadata_address_is_refused(): void
    {
        $this->expectException(EYazismaException::class);

        (new AkisHttpIstemci)->getir('http://169.254.169.254/latest/meta-data/');
    }

    #[DataProvider('kotuAdresler')]
    public function test_unsupported_or_unsafe_urls_are_refused(string $adres): void
    {
        $this->expectException(EYazismaException::class);

        (new AkisHttpIstemci)->getir($adres);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function kotuAdresler(): array
    {
        return [
            'file şeması' => ['file:///etc/passwd'],
            'ftp şeması' => ['ftp://ornek.test/x'],
            'kullanıcı bilgisi' => ['http://kullanici:parola@ornek.test/'],
            'şemasız' => ['//ornek.test/x'],
            'boş' => [''],
        ];
    }

    public function test_allowed_private_network_works_and_returns_the_body(): void
    {
        $istemci = new AkisHttpIstemci(ozelAdreslereIzin: true);

        $this->assertSame('merhaba', $istemci->getir($this->yerel('/tamam')));
        $this->assertSame('merhaba', $istemci->getir($this->yerel('/gecis')), 'Yönlendirme izlenmeli.');
        $this->assertSame('POST:veri', $istemci->gonder($this->yerel('/yanki'), 'veri', ['Content-Type' => 'application/octet-stream']));
    }

    public function test_oversized_response_is_refused(): void
    {
        $this->expectException(EYazismaException::class);
        $this->expectExceptionMessage('boyutu');

        (new AkisHttpIstemci(azamiBoyut: 1000, ozelAdreslereIzin: true))->getir($this->yerel('/buyuk'));
    }

    public function test_redirect_loop_is_cut(): void
    {
        $this->expectException(EYazismaException::class);
        $this->expectExceptionMessage('yönlendirme');

        (new AkisHttpIstemci(ozelAdreslereIzin: true))->getir($this->yerel('/dongu'));
    }

    public function test_every_redirect_hop_is_revalidated(): void
    {
        $this->expectException(EYazismaException::class);
        $this->expectExceptionMessage('izinli olmayan');

        // İlk adım izinli porttadır; yönlendirme hedefi (169.254.169.254:80) izinli portlarda değildir.
        (new AkisHttpIstemci(ozelAdreslereIzin: true, izinliPortlar: [self::$port]))->getir($this->yerel('/metadata'));
    }

    public function test_only_allowed_ports_are_used(): void
    {
        $this->expectException(EYazismaException::class);
        $this->expectExceptionMessage('izinli olmayan');

        (new AkisHttpIstemci(ozelAdreslereIzin: true, izinliPortlar: [80, 443]))->getir($this->yerel('/tamam'));
    }

    public function test_server_errors_are_reported(): void
    {
        $this->expectException(EYazismaException::class);
        $this->expectExceptionMessage('HTTP 500');

        (new AkisHttpIstemci(ozelAdreslereIzin: true))->getir($this->yerel('/hata'));
    }

    public function test_header_injection_is_refused(): void
    {
        $this->expectException(EYazismaException::class);

        (new AkisHttpIstemci(ozelAdreslereIzin: true))->gonder($this->yerel('/yanki'), 'x', ['X-Test' => "a\r\nX-Evil: 1"]);
    }
}
