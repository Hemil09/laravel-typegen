<?php

use Hemilrajput\TypeGen\Attributes\TypeScript;
use Hemilrajput\TypeGen\Generators\ModelGenerator;
use Hemilrajput\TypeGen\Mappers\CastTypeMapper;
use Hemilrajput\TypeGen\Relations\RelationDetector;
use Hemilrajput\TypeGen\Relations\RelationResolver;
use Hemilrajput\TypeGen\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

uses(TestCase::class);

class DepthRoleModel extends Model
{
    protected $table = 'depth_roles';

    protected $fillable = ['name'];
}

#[TypeScript(
    includeRelations: ['roles', 'membershipRoles', 'owner', 'nullableOwner'],
    withCount: ['roles', 'roles as active_roles_count'],
    withExists: ['roles'],
    withSum: ['roles:priority', 'roles as total_priority'],
)]
class DepthUserModel extends Model
{
    protected $table = 'depth_users';

    protected $fillable = ['name', 'owner_id', 'nullable_owner_id'];

    /** @var array<int, string> */
    protected $withCount = ['invoices'];

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(DepthRoleModel::class, 'depth_role_user', 'user_id', 'role_id')
            ->withPivot('assigned_by', 'is_primary')
            ->withTimestamps();
    }

    public function membershipRoles(): BelongsToMany
    {
        return $this->belongsToMany(DepthRoleModel::class, 'depth_role_user', 'user_id', 'role_id')
            ->as('membership')
            ->withPivot('assigned_by');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(DepthRoleModel::class, 'owner_id');
    }

    public function nullableOwner(): BelongsTo
    {
        return $this->belongsTo(DepthRoleModel::class, 'nullable_owner_id');
    }
}

beforeEach(function (): void {
    Schema::create('depth_roles', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->timestamps();
    });

    Schema::create('depth_users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->foreignId('owner_id');
        $table->foreignId('nullable_owner_id')->nullable();
        $table->timestamps();
    });

    Schema::create('depth_role_user', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('user_id');
        $table->foreignId('role_id');
        $table->string('assigned_by')->nullable();
        $table->boolean('is_primary')->default(false);
        $table->timestamps();
    });
});

it('generates pivot intersection types with schema types and custom pivot accessor', function (): void {
    $config = config('typegen');
    $mapper = new CastTypeMapper;
    $resolver = new RelationResolver(new RelationDetector, $mapper);
    $generator = new ModelGenerator($mapper, $resolver, $config);

    $result = $generator->generate(DepthUserModel::class);
    $block = $result['block'];

    expect($block)
        ->toContain('roles?: Relation<(DepthRoleModel & { pivot: { assigned_by: string | null; is_primary: number; created_at: string | null; updated_at: string | null } })[]>;')
        ->toContain('membershipRoles?: Relation<(DepthRoleModel & { membership: { assigned_by: string | null } })[]>;');
});

it('generates non-nullable BelongsTo when foreign key column is not nullable', function (): void {
    $config = config('typegen');
    $mapper = new CastTypeMapper;
    $resolver = new RelationResolver(new RelationDetector, $mapper);
    $generator = new ModelGenerator($mapper, $resolver, $config);

    $result = $generator->generate(DepthUserModel::class);
    $block = $result['block'];

    expect($block)
        ->toContain('owner?: Relation<DepthRoleModel>;')
        ->toContain('nullableOwner?: Relation<DepthRoleModel | null>;');
});

it('generates virtual withCount, withExists, and withSum attributes', function (): void {
    $config = config('typegen');
    $mapper = new CastTypeMapper;
    $resolver = new RelationResolver(new RelationDetector, $mapper);
    $generator = new ModelGenerator($mapper, $resolver, $config);

    $result = $generator->generate(DepthUserModel::class);
    $block = $result['block'];

    expect($block)
        ->toContain('roles_count?: number;')
        ->toContain('active_roles_count?: number;')
        ->toContain('invoices_count?: number;')
        ->toContain('roles_exists?: boolean;')
        ->toContain('roles_sum_priority?: number | null;')
        ->toContain('total_priority?: number | null;');
});
