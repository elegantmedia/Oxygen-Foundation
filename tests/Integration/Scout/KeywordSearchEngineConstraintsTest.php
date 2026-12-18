<?php

declare(strict_types=1);

namespace ElegantMedia\OxygenFoundation\Tests\Integration\Scout;

use ElegantMedia\OxygenFoundation\Scout\KeywordSearchEngine;
use ElegantMedia\OxygenFoundation\Tests\TestCase;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Scout\Builder;
use Laravel\Scout\Searchable;

class TenantSearchRecord extends Model
{
	use Searchable;
	use SoftDeletes;

	public $timestamps = false;

	protected $guarded = [];

	protected static function booted(): void
	{
		static::addGlobalScope('search_visible', function (EloquentBuilder $query) {
			$query->where('search_visible', true);
		});
	}

	public function getSearchableFields(): array
	{
		return ['name'];
	}
}

class KeywordSearchEngineConstraintsTest extends TestCase
{
	private KeywordSearchEngine $engine;

	protected function setUp(): void
	{
		parent::setUp();

		Schema::create('tenant_search_records', function (Blueprint $table) {
			$table->id();
			$table->unsignedInteger('tenant_id');
			$table->string('name');
			$table->string('status');
			$table->unsignedInteger('rank');
			$table->boolean('search_visible')->default(true);
			$table->softDeletes();
		});

		TenantSearchRecord::query()->insert([
			['id' => 1, 'tenant_id' => 1, 'name' => 'shared alpha', 'status' => 'visible', 'rank' => 1, 'search_visible' => true],
			['id' => 2, 'tenant_id' => 2, 'name' => 'shared other tenant', 'status' => 'visible', 'rank' => 6, 'search_visible' => true],
			['id' => 3, 'tenant_id' => 1, 'name' => 'shared hidden', 'status' => 'hidden', 'rank' => 5, 'search_visible' => true],
			['id' => 4, 'tenant_id' => 1, 'name' => 'shared outside allow list', 'status' => 'visible', 'rank' => 4, 'search_visible' => true],
			['id' => 5, 'tenant_id' => 1, 'name' => 'shared deny listed', 'status' => 'visible', 'rank' => 3, 'search_visible' => true],
			['id' => 6, 'tenant_id' => 1, 'name' => 'unrelated', 'status' => 'visible', 'rank' => 7, 'search_visible' => true],
			['id' => 7, 'tenant_id' => 1, 'name' => 'shared beta', 'status' => 'visible', 'rank' => 2, 'search_visible' => true],
			['id' => 8, 'tenant_id' => 1, 'name' => 'shared scoped out', 'status' => 'visible', 'rank' => 8, 'search_visible' => false],
		]);

		config(['scout.soft_delete' => true]);

		$this->engine = new KeywordSearchEngine();
	}

	public function testSearchAppliesEveryBuilderConstraintBeforeMaterializingResults(): void
	{
		$results = $this->engine->search($this->constrainedBuilder()->take(1));

		$this->assertSame([7], $results->modelKeys());
	}

	public function testPaginateAppliesAuthorizationConstraintsAndPreservesOrdering(): void
	{
		$results = $this->engine->paginate($this->constrainedBuilder(), 10, 1);

		$this->assertSame([7, 1], $results->getCollection()->modelKeys());
		$this->assertSame(2, $results->total());
	}

	public function testPublicSearchPreservesEveryAuthorizationConstraint(): void
	{
		$results = TenantSearchRecord::search(
			'shared',
			fn ($query, $builder, $term) => $query->where('name', 'LIKE', $term . '%')
		)
			->query(fn ($query) => $query->where('tenant_id', 1))
			->where('rank', '>=', 2)
			->whereIn('id', [2, 5, 7, 8])
			->whereNotIn('id', [5])
			->orderBy('rank', 'desc')
			->get();

		$this->assertSame([7], $results->modelKeys());
	}

	public function testPublicSearchHonorsAnEmptyAllowList(): void
	{
		$results = TenantSearchRecord::search('shared')
			->whereIn('id', [])
			->get();

		$this->assertSame([], $results->modelKeys());
	}

	public function testPublicPaginationCapsPageIdsAndTotals(): void
	{
		$firstPage = $this->publicPaginationBuilder()->take(3)->paginate(2, 'search_page', 1);
		$secondPage = $this->publicPaginationBuilder()->take(3)->paginate(2, 'search_page', 2);
		$simpleSecondPage = $this->publicPaginationBuilder()->take(3)->simplePaginate(2, 'simple_page', 2);

		$this->assertSame([4, 5], $firstPage->getCollection()->modelKeys());
		$this->assertSame([7], $secondPage->getCollection()->modelKeys());
		$this->assertSame([7], $simpleSecondPage->getCollection()->modelKeys());
		$this->assertSame(3, $firstPage->total());
		$this->assertSame(3, $secondPage->total());
		$this->assertSame('search_page', $secondPage->getPageName());
		$this->assertSame('simple_page', $simpleSecondPage->getPageName());
		$this->assertFalse($simpleSecondPage->hasMorePages());
	}

	public function testPublicSearchAndPaginationHonorAZeroLimit(): void
	{
		$searchResults = $this->publicPaginationBuilder()->take(0)->get();
		$paginatedResults = $this->publicPaginationBuilder()->take(0)->paginate(2, 'search_page', 1);

		$this->assertSame([], $searchResults->modelKeys());
		$this->assertSame([], $paginatedResults->getCollection()->modelKeys());
		$this->assertSame(0, $paginatedResults->total());
	}

	public function testCallbacksAreGroupedAndAdditiveAcrossResultModes(): void
	{
		foreach (['search', 'query'] as $callbackType) {
			$builder = function () use ($callbackType): Builder {
				if ($callbackType === 'search') {
					$builder = TenantSearchRecord::search(
						'shared',
						fn ($query) => $query->where('id', 2)->orWhere('id', 7)
					);
				} else {
					$builder = TenantSearchRecord::search('shared')
						->query(fn ($query) => $query->where('id', 2)->orWhere('id', 7));
				}

				return $builder
					->where('tenant_id', 1)
					->orderBy('id');
			};

			$results = $builder()->get();
			$paginated = $builder()->paginate(10, $callbackType . '_page', 1);
			$simplePaginated = $builder()->simplePaginate(10, $callbackType . '_simple_page', 1);

			$this->assertSame([7], $results->modelKeys());
			$this->assertSame([7], $paginated->getCollection()->modelKeys());
			$this->assertSame(1, $paginated->total());
			$this->assertSame([7], $simplePaginated->getCollection()->modelKeys());
		}
	}

	public function testQueryCallbackRespectsAnEmptyAllowListAndLimit(): void
	{
		$builder = fn () => TenantSearchRecord::search('shared')
			->query(fn ($query) => $query->where('id', 2)->orWhere('id', 7))
			->where('tenant_id', 1)
			->whereIn('id', [])
			->take(3);

		$results = $builder()->get();
		$paginated = $builder()->paginate(10, 'empty_page', 1);

		$this->assertSame([], $results->modelKeys());
		$this->assertSame([], $paginated->getCollection()->modelKeys());
		$this->assertSame(0, $paginated->total());
	}

	public function testSearchCallbackIsAdditiveForAllKeywordValues(): void
	{
		$expectedResults = [
			['alpha', [1]],
			['other tenant', []],
			['0', []],
		];

		foreach ($expectedResults as [$term, $expected]) {
			$results = TenantSearchRecord::search(
				$term,
				fn ($query) => $query->where('tenant_id', 1)
			)
				->orderBy('id')
				->get();

			$this->assertSame($expected, $results->modelKeys());
		}
	}

	public function testSearchAndQueryCallbacksKeepIndependentGroups(): void
	{
		$results = TenantSearchRecord::search(
			'shared',
			fn ($query) => $query
				->whereIn('id', [1, 2])
				->orWhere('id', 7)
				->orderBy('id', 'desc')
		)
			->query(fn ($query) => $query->where('tenant_id', 1)->orWhere('id', 8))
			->get();

		$this->assertSame([7, 1], $results->modelKeys());
	}

	public function testScoutSoftDeleteModesPreserveModelScopes(): void
	{
		DB::table('tenant_search_records')
			->whereIn('id', [2, 7, 8])
			->update(['deleted_at' => now()]);

		$builder = fn () => TenantSearchRecord::search('shared')
			->query(fn ($query) => $query->where('tenant_id', 1))
			->whereIn('id', [1, 2, 7, 8])
			->orderBy('id');

		$default = $builder()->get();
		$onlyTrashed = $builder()->onlyTrashed()->get();
		$withTrashed = $builder()->withTrashed()->paginate(10, 'trashed_page', 1);

		$this->assertSame([1], $default->modelKeys());
		$this->assertSame([7], $onlyTrashed->modelKeys());
		$this->assertSame([1, 7], $withTrashed->getCollection()->modelKeys());
		$this->assertSame(2, $withTrashed->total());

		config(['scout.soft_delete' => false]);

		$this->assertSame([1], $builder()->get()->modelKeys());
	}

	private function constrainedBuilder(): Builder
	{
		return (new Builder(new TenantSearchRecord(), 'shared'))
			->query(fn ($query) => $query->where('tenant_id', 1))
			->where('status', 'visible')
			->whereIn('id', [1, 2, 3, 5, 6, 7])
			->whereNotIn('id', [5])
			->orderBy('rank', 'desc');
	}

	private function publicPaginationBuilder(): Builder
	{
		return TenantSearchRecord::search('shared')
			->query(fn ($query) => $query->where('tenant_id', 1))
			->where('status', 'visible')
			->orderBy('rank', 'desc');
	}
}
