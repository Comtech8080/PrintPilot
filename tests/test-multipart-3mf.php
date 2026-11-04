#!/usr/bin/env php
<?php
declare(strict_types=1);

if (!class_exists('ZipArchive')) {
    final class ZipArchive
    {
        public const CREATE = 1;
        public const OVERWRITE = 2;
        public const RDONLY = 4;
        private static array $archives = [];
        private string $path = '';
        private array $entries = [];
        public int $numFiles = 0;

        public function open(string $path, int $flags = 0): bool
        {
            $this->path = $path;
            if (($flags & self::CREATE) || ($flags & self::OVERWRITE)) {
                $this->entries = [];
                @touch($path);
            } else {
                if (!isset(self::$archives[$path])) return false;
                $this->entries = self::$archives[$path];
            }
            $this->numFiles = count($this->entries);
            return true;
        }

        public function addFromString(string $name, string $contents): bool
        {
            $this->entries[$name] = $contents;
            $this->numFiles = count($this->entries);
            return true;
        }

        public function getNameIndex(int $index): string|false
        {
            return array_keys($this->entries)[$index] ?? false;
        }

        public function getFromName(string $name): string|false
        {
            return $this->entries[$name] ?? false;
        }

        public function statIndex(int $index): array|false
        {
            $name = $this->getNameIndex($index);
            if ($name === false) return false;
            return ['name' => $name, 'size' => strlen($this->entries[$name])];
        }

        public function close(): bool
        {
            self::$archives[$this->path] = $this->entries;
            return true;
        }
    }
}

$testRoot = dirname(__DIR__);
$geometryPath = is_file($testRoot . '/src/geometry.php') ? $testRoot . '/src/geometry.php' : $testRoot . '/app/src/geometry.php';
require_once $geometryPath;

if (!class_exists('DOMDocument')) {
    $matrix = matrix_from_3mf_transform('1 0 0 0 1 0 0 0 1 10 20 30');
    $point = matrix_transform_point($matrix, [1.0, 2.0, 3.0]);
    if (array_map('intval', $point) !== [11, 22, 33]) {
        throw new RuntimeException('3MF transformation matrix self-test failed.');
    }
    fwrite(STDOUT, "Multipart 3MF matrix test passed; full XML integration test deferred to the target installer.\n");
    exit(0);
}

$temporaryDirectory = sys_get_temp_dir() . '/printpilot-3mf-test-' . bin2hex(random_bytes(5));
$archivePath = $temporaryDirectory . '/multipart.3mf';
if (!mkdir($temporaryDirectory, 0700, true) && !is_dir($temporaryDirectory)) {
    throw new RuntimeException('Unable to create the multipart 3MF test directory.');
}

$rootModel = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<model unit="millimeter" xml:lang="en-US"
 xmlns="http://schemas.microsoft.com/3dmanufacturing/core/2015/02"
 xmlns:p="http://schemas.microsoft.com/3dmanufacturing/production/2015/06">
 <resources>
  <object id="10" type="model">
   <components>
    <component objectid="1" p:path="/3D/Objects/object_1.model" />
    <component objectid="1" p:path="/3D/Objects/object_2.model" transform="1 0 0 0 1 0 0 0 1 10 20 0" />
   </components>
  </object>
 </resources>
 <build><item objectid="10" /><item objectid="10" /></build>
</model>
XML;

$objectOne = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<model unit="millimeter" xmlns="http://schemas.microsoft.com/3dmanufacturing/core/2015/02">
 <resources><object id="1" type="model"><mesh>
  <vertices><vertex x="0" y="0" z="0"/><vertex x="1" y="0" z="0"/><vertex x="0" y="1" z="0"/></vertices>
  <triangles><triangle v1="0" v2="1" v3="2"/></triangles>
 </mesh></object></resources>
</model>
XML;

$objectTwo = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<model unit="millimeter" xmlns="http://schemas.microsoft.com/3dmanufacturing/core/2015/02">
 <resources><object id="1" type="model"><mesh>
  <vertices><vertex x="0" y="0" z="0"/><vertex x="1" y="0" z="0"/><vertex x="0" y="1" z="0"/></vertices>
  <triangles><triangle v1="0" v2="1" v3="2"/></triangles>
 </mesh></object></resources>
</model>
XML;

$contentTypes = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
 <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
 <Default Extension="model" ContentType="application/vnd.ms-package.3dmanufacturing-3dmodel+xml"/>
</Types>
XML;
$relationships = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
 <Relationship Target="/3D/3dmodel.model" Id="rel0" Type="http://schemas.microsoft.com/3dmanufacturing/2013/01/3dmodel"/>
</Relationships>
XML;

$zip = new ZipArchive();
if ($zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    throw new RuntimeException('Unable to create the multipart 3MF test archive.');
}
$zip->addFromString('[Content_Types].xml', $contentTypes);
$zip->addFromString('_rels/.rels', $relationships);
$zip->addFromString('3D/3dmodel.model', $rootModel);
$zip->addFromString('3D/Objects/object_1.model', $objectOne);
$zip->addFromString('3D/Objects/object_2.model', $objectTwo);
$zip->close();

try {
    $mesh = load_mesh($archivePath, '3mf', 100);
    if ((int) $mesh['source_triangle_count'] !== 2 || (int) $mesh['triangle_count'] !== 2) {
        throw new RuntimeException('Multipart 3MF triangle resolution failed.');
    }
    if (empty($mesh['multipart']) || (int) ($mesh['part_count'] ?? 0) !== 2 || (int) ($mesh['resource_count'] ?? 0) < 3) {
        throw new RuntimeException('Multipart 3MF assembly metadata is incorrect.');
    }
    $max = $mesh['bounds']['max'];
    if (abs((float) $max[0] - 11.0) > 0.001 || abs((float) $max[1] - 21.0) > 0.001) {
        throw new RuntimeException('Multipart 3MF component transforms were not applied correctly.');
    }
    fwrite(STDOUT, "Multipart 3MF integration test passed.\n");
} finally {
    @unlink($archivePath);
    @rmdir($temporaryDirectory);
}
