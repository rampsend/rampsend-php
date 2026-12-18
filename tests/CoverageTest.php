<?php

declare(strict_types=1);

namespace Rampsend\Tests;

use Rampsend\Generated\OperationMap;

/** Every operation of the API document is reachable as $client->resource->method(). */
final class CoverageTest extends TestCase
{
    public function testEveryOperationIsReachable(): void
    {
        $c = $this->client();
        self::assertNotEmpty(OperationMap::OPERATIONS);
        foreach (OperationMap::OPERATIONS as $id => [$path, $method]) {
            $obj = $c;
            foreach ($path as $prop) {
                self::assertTrue(property_exists($obj, $prop), "$id: missing ->$prop");
                $obj = $obj->{$prop};
            }
            self::assertTrue(method_exists($obj, $method), "$id: missing $method()");
        }
    }

    public function testMatchesTheSharedManifest(): void
    {
        $file = getenv('SDK_MANIFEST') ?: __DIR__ . '/../spec/manifest.json';
        self::assertFileExists($file);
        $m = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $ids = array_map(fn ($o) => $o['operation_id'], $m['operations']);
        sort($ids);
        $ours = array_keys(OperationMap::OPERATIONS);
        sort($ours);
        self::assertSame($ids, $ours, 'run: node sdks/tools/gen-php.mjs');

        // Every operation is reachable under its manifest name (resource path + method, camelCase).
        $map = \Rampsend\Generated\OperationMap::OPERATIONS;
        foreach ($m['operations'] as $op) {
            [$path, $method] = $map[$op['operation_id']];
            self::assertSame($op['name'], implode('.', [...$path, $method]), $op['operation_id']);
        }
        self::assertSame($m['api_version'], \Rampsend\Client::API_VERSION);
    }
}
