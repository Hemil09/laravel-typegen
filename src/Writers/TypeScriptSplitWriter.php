<?php

namespace Hemilrajput\TypeGen\Writers;

use Hemilrajput\TypeGen\Support\TypeMapperHelper;
use Illuminate\Support\Facades\File;

/** @internal */
class TypeScriptSplitWriter
{
    public function __construct(protected array $config) {}

    public function write(array $blocks): string
    {
        $path = $this->config['output']['path'];
        $dir = dirname((string) $path).'/'.pathinfo((string) $path, PATHINFO_FILENAME);

        if (! TypeMapperHelper::isSafePath($dir)) {
            throw new \RuntimeException("Output path [{$dir}] is outside the project root. This is a security risk.");
        }

        if (is_dir($dir)) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($iterator as $file) {
                if ($file->isDir()) {
                    @rmdir($file->getRealPath());
                } elseif ($file->getExtension() === 'ts') {
                    File::delete($file->getRealPath());
                }
            }
        } else {
            @mkdir($dir, 0755, recursive: true);
        }

        $files = $this->buildFiles($blocks);
        foreach ($files as $filePath => $content) {
            $fullPath = "{$dir}/{$filePath}";
            $catDir = dirname($fullPath);
            @mkdir($catDir, 0755, recursive: true);
            file_put_contents($fullPath, $content);
        }

        return $dir;
    }

    public function check(array $blocks): bool
    {
        $path = $this->config['output']['path'];
        $dir = dirname((string) $path).'/'.pathinfo((string) $path, PATHINFO_FILENAME);

        if (! is_dir($dir)) {
            return false;
        }

        $files = $this->buildFiles($blocks);

        // Check if all generated files match disk
        foreach ($files as $filePath => $content) {
            $fullPath = "{$dir}/{$filePath}";
            if (! file_exists($fullPath) || file_get_contents($fullPath) !== $content) {
                return false;
            }
        }
        $normalizedDir = str_replace('\\', '/', (string) realpath($dir));
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'ts') {
                $relPath = str_replace('\\', '/', substr((string) $file->getRealPath(), strlen($normalizedDir) + 1));
                if (! isset($files[$relPath])) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @return array<string,string> */
    protected function buildFiles(array $blocks): array
    {
        $banner = $this->config['output']['banner'] ?? '';
        $typeOnly = (bool) ($this->config['output']['type_only_imports'] ?? false);
        $zodEnabled = (bool) ($this->config['output']['zod'] ?? false);
        $importPrefix = $typeOnly ? 'import type' : 'import';
        $entries = [];
        $byName = [];

        foreach ($blocks as $block) {
            if (($block['category'] ?? '') === 'Imports') {
                continue;
            }

            if (preg_match('/export\s+(?:interface|type|enum)\s+(\w+)/', (string) $block['content'], $match)) {
                $typeName = $match[1];
                $category = (string) $block['category'];
                $key = "{$category}/{$typeName}";

                $entries[$key] = [
                    'name' => $typeName,
                    'category' => $category,
                    'content' => (string) $block['content'],
                ];
                $byName[$typeName][$category] = $key;
            }
        }

        $categories = [];
        $files = [];

        foreach ($entries as $myKey => $info) {
            $myCat = $info['category'];
            $typeName = $info['name'];
            $myContent = $info['content'];
            $searchable = $this->stripNonTypeTokens($myContent);

            $imports = [];
            if ($zodEnabled && preg_match('/\bz\./', $searchable)) {
                $imports[] = "import { z } from 'zod';";
            }

            foreach ($byName as $otherType => $catKeys) {
                $targetKey = $this->resolveTargetKey($otherType, $myCat, $myKey, $catKeys);
                if ($targetKey === null) {
                    continue;
                }

                if (preg_match('/\b'.preg_quote($otherType, '/').'\b/', $searchable)) {
                    $otherCat = $entries[$targetKey]['category'];
                    $from = $myCat === $otherCat ? "./{$otherType}" : "../{$otherCat}/{$otherType}";
                    $imports[] = "{$importPrefix} { {$otherType} } from '{$from}';";
                }
            }

            $imports = array_values(array_unique($imports));

            $fileContent = $banner;
            if ($imports !== []) {
                $fileContent .= implode("\n", $imports)."\n\n";
            }
            $fileContent .= $myContent."\n";

            $files["{$myCat}/{$typeName}.ts"] = $fileContent;
            $categories[$myCat][] = $typeName;
        }

        foreach ($categories as $cat => $types) {
            $indexLines = [$banner];
            foreach ($types as $type) {
                $indexLines[] = "export * from './{$type}';";
            }
            $files["{$cat}/index.ts"] = implode("\n", $indexLines)."\n";
        }

        $rootLines = [$banner];
        foreach (array_keys($categories) as $cat) {
            $rootLines[] = "export * from './{$cat}';";
        }
        $files['index.ts'] = implode("\n", $rootLines)."\n";

        return $files;
    }

    /**
     * Strip comments, string literals, and object property keys so identifier matching only sees type positions.
     */
    protected function stripNonTypeTokens(string $content): string
    {
        $stripped = preg_replace([
            '/\/\*[\s\S]*?\*\//',
            '/\/\/[^\n]*/',
            '/\'(?:\\\\.|[^\'\\\\])*\'/',
            '/"(?:\\\\.|[^"\\\\])*"/',
            '/^\s*(?:readonly\s+)?[a-zA-Z_$][\w$]*\??\s*:/m',
        ], ' ', $content);

        return $stripped ?? $content;
    }

    /**
     * @param  array<string, string>  $catKeys
     */
    protected function resolveTargetKey(string $otherType, string $myCat, string $myKey, array $catKeys): ?string
    {
        if (isset($catKeys[$myCat]) && $catKeys[$myCat] !== $myKey) {
            return $catKeys[$myCat];
        }

        $preference = ['Models', 'Enums', 'Resources', 'Requests', 'Support'];
        foreach ($preference as $preferredCat) {
            if (isset($catKeys[$preferredCat]) && $catKeys[$preferredCat] !== $myKey) {
                return $catKeys[$preferredCat];
            }
        }

        foreach ($catKeys as $key) {
            if ($key !== $myKey) {
                return $key;
            }
        }

        return null;
    }
}
