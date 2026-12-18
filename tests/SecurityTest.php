<?php

declare(strict_types=1);

namespace Rampsend\Tests;

use Rampsend\Client;
use Rampsend\Exception\ApiException;
use Rampsend\Transport\CurlTransport;
use Rampsend\Transport\Request;

final class SecurityTest extends TestCase
{
    public function testClientDumpsRedactTheKey(): void
    {
        $c = $this->client();
        ob_start();
        var_dump($c);
        $dump = (string) ob_get_clean();
        self::assertStringNotContainsString(self::KEY, $dump);
        self::assertStringNotContainsString(self::KEY, print_r($c, true));
        self::assertStringContainsString('[redacted]', $dump);
        self::assertStringNotContainsString(self::KEY, (string) @var_export($c, true));
        self::assertStringNotContainsString(self::KEY, print_r((array) $c, true));
        self::assertStringNotContainsString(self::KEY, json_encode((array) $c) ?: '');
        self::assertStringNotContainsString(self::KEY, print_r($c->emails, true));
    }

    public function testRequestDumpsRedactAuthorization(): void
    {
        $r = new Request('GET', 'https://x.test', ['Authorization' => 'Bearer ' . self::KEY], null, 1, 1);
        ob_start();
        var_dump($r);
        $dump = (string) ob_get_clean();
        self::assertStringNotContainsString(self::KEY, $dump);
        self::assertStringNotContainsString(self::KEY, print_r($r, true));
        self::assertStringNotContainsString(self::KEY, var_export($r, true));
        self::assertStringNotContainsString(self::KEY, print_r((array) $r, true));
        self::assertSame('Bearer ' . self::KEY, $r->headers()['Authorization']);
    }

    public function testClientAndRequestRefuseSerialization(): void
    {
        $c = $this->client();
        try {
            serialize($c);
            self::fail('serialized');
        } catch (\LogicException) {
        }
        $this->expectException(\LogicException::class);
        serialize(new Request('GET', 'https://x.test', ['Authorization' => 'Bearer ' . self::KEY], null, 1, 1));
    }

    public function testExceptionsNeverContainTheKey(): void
    {
        $c = $this->client(['max_retries' => 0]);
        $this->transport->problem(401, 'invalid_api_key');
        try {
            $c->account->get();
            self::fail('no exception');
        } catch (ApiException $e) {
            self::assertStringNotContainsString(self::KEY, $e->getMessage());
            self::assertStringNotContainsString(self::KEY, (string) $e);
            self::assertStringNotContainsString(self::KEY, print_r($e->getTrace(), true));
        }
    }

    public function testCurlTransportRefusesRedirectsAndVerifiesTls(): void
    {
        // Configuration check: the source pins these options (no network needed).
        $src = (string) file_get_contents((new \ReflectionClass(CurlTransport::class))->getFileName());
        self::assertStringContainsString('CURLOPT_FOLLOWLOCATION => false', $src);
        self::assertStringContainsString('CURLOPT_SSL_VERIFYPEER => true', $src);
        self::assertStringContainsString('CURLOPT_SSL_VERIFYHOST => 2', $src);
        self::assertStringNotContainsString('SSL_VERIFYPEER => false', $src);
    }

    public function testCurlTransportAgainstLocalServerDoesNotFollowRedirect(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open unavailable');
        }
        $dir = sys_get_temp_dir() . '/rs-php-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/router.php', '<?php if (str_contains($_SERVER["REQUEST_URI"], "/big")) { echo str_repeat("x", 4096); return; } if (str_contains($_SERVER["REQUEST_URI"], "/redirect")) { header("Location: http://127.0.0.1:1/steal", true, 302); return; } header("Content-Type: application/json"); echo json_encode(["auth" => $_SERVER["HTTP_AUTHORIZATION"] ?? null]);');
        $port = random_int(20000, 40000);
        $proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", $dir . '/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        try {
            $ok = false;
            for ($i = 0; $i < 50 && !$ok; $i++) {
                usleep(100_000);
                $s = @fsockopen('127.0.0.1', $port);
                if ($s) {
                    fclose($s);
                    $ok = true;
                }
            }
            if (!$ok) {
                self::markTestSkipped('could not start the local server');
            }
            $t = new CurlTransport();
            $res = $t->send(new Request('GET', "http://127.0.0.1:$port/redirect", ['Authorization' => 'Bearer x'], null, 5, 5));
            self::assertSame(302, $res->status);

            $small = new CurlTransport(100);
            try {
                $small->send(new Request('GET', "http://127.0.0.1:$port/big", [], null, 5, 5));
                self::fail('oversized body accepted');
            } catch (\Rampsend\Exception\ConnectionException $e) {
                self::assertStringContainsString('larger', $e->getMessage());
            }

            $c = new Client(self::KEY, ['base_url' => "http://127.0.0.1:$port/api/v1"]);
            self::assertSame(['auth' => 'Bearer ' . self::KEY], $c->account->get());
        } finally {
            proc_terminate($proc);
            proc_close($proc);
            @unlink($dir . '/router.php');
            @rmdir($dir);
        }
    }

    public function testLibraryHeadersCannotBeOverridden(): void
    {
        foreach (['Authorization', 'Content-Type', 'User-Agent', 'user-agent'] as $h) {
            try {
                $this->client(['headers' => [$h => 'x']]);
                self::fail("$h was accepted");
            } catch (\Rampsend\Exception\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testBaseUrlWithUserInfoRefused(): void
    {
        $this->expectException(\Rampsend\Exception\InvalidArgumentException::class);
        $this->client(['base_url' => 'https://user:pass@app.rampsend.com/api/v1']);
    }
}
