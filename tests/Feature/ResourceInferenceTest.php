<?php

use Hemilrajput\TypeGen\Attributes\TypeScript;
use Hemilrajput\TypeGen\Generators\ResourceGenerator;
use Hemilrajput\TypeGen\Mappers\CastTypeMapper;
use Hemilrajput\TypeGen\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Schema;

uses(TestCase::class);

class RichInferenceModel extends Model
{
    protected $table = 'rich_inference_models';

    protected $fillable = ['title', 'bio', 'score'];

    public function displayScore(): int
    {
        return 42;
    }
}

#[TypeScript(model: RichInferenceModel::class)]
class RichInferenceResource extends JsonResource
{
    public function formattedLabel(): ?string
    {
        return 'label';
    }

    public function toArray(Request $request): array
    {
        return [
            'direct_prop' => $this->resource->title,
            'model_method' => $this->resource->displayScore(),
            'resource_method' => $this->formattedLabel(),
            'ternary_branch' => $this->score > 0 ? 'positive' : 0,
            'coalesce_bio' => $this->bio ?? 'N/A',
            'elvis_bio' => $this->bio ?: 'N/A',
            'cast_int' => (int) $this->score,
            'is_valid' => ! $this->bio,
            'full_label' => $this->title.'!',
            'meta' => [
                'count' => 1,
                'active' => true,
            ],
        ];
    }
}

beforeEach(function (): void {
    Schema::create('rich_inference_models', function (Blueprint $table): void {
        $table->id();
        $table->string('title');
        $table->string('bio')->nullable();
        $table->integer('score');
        $table->timestamps();
    });
});

it('infers ternary, coalesce, casts, booleans, nested arrays, and resource/model method return types', function (): void {
    $generator = new ResourceGenerator(new CastTypeMapper, config('typegen'));
    $ts = $generator->generate(RichInferenceResource::class);

    expect($ts)
        ->toContain('direct_prop: string;')
        ->toContain('model_method: number;')
        ->toContain('resource_method: string | null;')
        ->toContain('ternary_branch: string | number;')
        ->toContain('coalesce_bio: string;')
        ->toContain('elvis_bio: string;')
        ->toContain('cast_int: number;')
        ->toContain('is_valid: boolean;')
        ->toContain('full_label: string;')
        ->toContain('meta: { count: number; active: boolean };');
});
