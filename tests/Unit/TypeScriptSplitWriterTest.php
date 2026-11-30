<?php

use Hemilrajput\TypeGen\Tests\TestCase;
use Hemilrajput\TypeGen\Writers\TypeScriptSplitWriter;
use Illuminate\Support\Facades\File;

uses(TestCase::class);

it('preserves same-named types across categories and ignores string/comment false positives', function (): void {
    $dir = sys_get_temp_dir().'/typegen_split_test_'.uniqid();

    $config = array_replace_recursive(config('typegen'), [
        'output' => [
            'path' => $dir.'/generated.ts',
            'split' => true,
            'zod' => true,
            'type_only_imports' => true,
            'banner' => "// AUTO-GENERATED\n",
        ],
    ]);

    $writer = new TypeScriptSplitWriter($config);
    $outDir = $writer->write([
        ['category' => 'Support', 'content' => 'export type Relation<T> = T;'],
        ['category' => 'Models', 'content' => "export interface User {\n  id: number;\n}"],
        ['category' => 'Resources', 'content' => "export interface User {\n  name: string;\n}"],
        ['category' => 'Models', 'content' => "export interface Role {\n  id: number;\n}"],
        ['category' => 'Models', 'content' => "export interface Account {\n  // User comment should not trigger import\n  kind: 'User';\n  roles?: Relation<(Role & { pivot: { assigned_by: string | null } })[]>;\n}"],
    ]);

    expect(file_exists("{$outDir}/Models/User.ts"))->toBeTrue()
        ->and(file_exists("{$outDir}/Resources/User.ts"))->toBeTrue();

    $accountContent = file_get_contents("{$outDir}/Models/Account.ts");
    expect($accountContent)
        ->toContain("import type { Relation } from '../Support/Relation';")
        ->toContain("import type { Role } from './Role';")
        ->not->toContain('import type { User }');

    // Cleanup
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($outDir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $file) {
        $file->isDir() ? rmdir($file->getRealPath()) : File::delete($file->getRealPath());
    }
    rmdir($outDir);
});
