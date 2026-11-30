<?php

use Hemilrajput\TypeGen\Tests\Fixtures\Models\User;
use Hemilrajput\TypeGen\Tests\TestCase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

uses(TestCase::class);

it('generates route types for named routes', function (): void {
    Route::get('/users', fn (): string => 'index')->name('users.index');
    Route::get('/users/{user}', fn (): string => 'show')->name('users.show');
    Route::get('/posts/{post}/{comment?}', fn (): string => 'show')->name('posts.comments.show');
    Route::get('/unnamed', fn (): string => 'unnamed'); // should be ignored

    $outputPath = sys_get_temp_dir().'/routes.ts';
    config()->set('typegen.output.routes_path', $outputPath);

    $this->artisan('typescript:routes')->assertSuccessful();

    $contents = file_get_contents($outputPath);

    expect($contents)
        ->toContain('export type RouteName =')
        ->toContain("'posts.comments.show'")
        ->toContain("'users.index'")
        ->toContain("'users.show'")
        ->not->toContain("'unnamed'")
        ->toContain("T extends 'users.index' ? {} :")
        ->toContain("T extends 'users.show' ? { user: string | number } :")
        ->toContain("T extends 'posts.comments.show' ? { post: string | number; comment?: string | number } :");

    File::delete($outputPath);
});

it('respects the --dry-run flag for routes', function (): void {
    Route::get('/users', fn (): string => 'index')->name('users.index');

    $outputPath = sys_get_temp_dir().'/routes_dry.ts';
    config()->set('typegen.output.routes_path', $outputPath);

    File::delete($outputPath);

    $this->artisan('typescript:routes', ['--dry-run' => true])
        ->assertSuccessful();

    expect(file_exists($outputPath))->toBeFalse();
});

it('infers route parameter types from bound Eloquent models', function (): void {
    Route::get('/users/{user}', fn (User $user): string => 'show')->name('users.show');

    $outputPath = sys_get_temp_dir().'/routes_models.ts';
    config()->set('typegen.output.routes_path', $outputPath);

    $this->artisan('typescript:routes')->assertSuccessful();

    $contents = file_get_contents($outputPath);

    // User model has integer primary key, so user should be 'number'
    expect($contents)->toContain("T extends 'users.show' ? { user: number } :");

    File::delete($outputPath);
});

it('emits WayfinderRouteDefinition and WayfinderRoutes when routes.wayfinder is enabled', function (): void {
    Route::get('/users', fn (): string => 'index')->name('users.index');
    Route::get('/users/{user}', fn (User $user): string => 'show')->name('users.show');

    $outputPath = sys_get_temp_dir().'/routes_wayfinder.ts';
    config()->set('typegen.output.routes_path', $outputPath);
    config()->set('typegen.routes.wayfinder', true);

    $this->artisan('typescript:routes')->assertSuccessful();

    $contents = file_get_contents($outputPath);

    expect($contents)
        ->toContain('export interface WayfinderRouteDefinition<TParams = Record<string, never>>')
        ->toContain('export type WayfinderRoutes = {')
        ->toContain("'users.index': WayfinderRouteDefinition;")
        ->toContain("'users.show': WayfinderRouteDefinition<{ user: number }>;");

    File::delete($outputPath);
});
