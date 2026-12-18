<?php

declare(strict_types=1);

namespace ElegantMedia\OxygenFoundation\Scout;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\LazyCollection;
use Laravel\Scout\Builder;
use Laravel\Scout\Contracts\PaginatesEloquentModelsUsingDatabase;
use Laravel\Scout\Engines\Engine;

class KeywordSearchEngine extends Engine implements PaginatesEloquentModelsUsingDatabase
{
	/**
	 * Update the given model in the index.
	 */
	public function update($models): void
	{
		// Not required for keyword search
	}

	/**
	 * Remove the given model from the index.
	 */
	public function delete($models): void
	{
		// Not required for keyword search
	}

	/**
	 * Perform the given search on the engine.
	 */
	public function search(Builder $builder): Collection
	{
		return $this->performSearch($builder)->get();
	}

	/**
	 * Perform the given search on the engine.
	 */
	public function paginate(Builder $builder, $perPage, $page)
	{
		return $this->paginateUsingDatabase($builder, $perPage, 'page', $page);
	}

	/**
	 * Paginate the given search using the database.
	 */
	public function paginateUsingDatabase(Builder $builder, $perPage, $pageName, $page)
	{
		$query = $this->performSearch($builder, false);
		$perPage = (int) ($perPage ?: $builder->model->getPerPage());
		$page = (int) ($page ?: Paginator::resolveCurrentPage($pageName));

		if ($builder->limit === null) {
			return $query->paginate($perPage, ['*'], $pageName, $page);
		}

		$limit = max(0, (int) $builder->limit);
		$total = $limit === 0
			? 0
			: min($query->toBase()->getCountForPagination(), $limit);
		$items = $this->getLimitedPage($builder, $query, $perPage, $page, $limit);

		return new LengthAwarePaginator($items, $total, $perPage, $page, [
			'path' => Paginator::resolveCurrentPath(),
			'pageName' => $pageName,
		]);
	}

	/**
	 * Simple paginate the given search using the database.
	 */
	public function simplePaginateUsingDatabase(Builder $builder, $perPage, $pageName, $page)
	{
		$query = $this->performSearch($builder, false);
		$perPage = (int) ($perPage ?: $builder->model->getPerPage());
		$page = (int) ($page ?: Paginator::resolveCurrentPage($pageName));

		if ($builder->limit === null) {
			return $query->simplePaginate($perPage, ['*'], $pageName, $page);
		}

		$limit = max(0, (int) $builder->limit);
		$items = $this->getLimitedPage($builder, $query, $perPage, $page, $limit, true);

		return new Paginator($items, $perPage, $page, [
			'path' => Paginator::resolveCurrentPath(),
			'pageName' => $pageName,
		]);
	}

	/**
	 * Pluck and return the primary keys of the given results.
	 */
	public function mapIds($results): SupportCollection
	{
		return $results->modelKeys();
	}

	/**
	 * Map the given results to instances of the given model.
	 */
	public function map(Builder $builder, $results, $model): Collection
	{
		return $results;
	}

	/**
	 * Map the given results to instances of the given model via a lazy collection.
	 */
	public function lazyMap(Builder $builder, $results, $model): LazyCollection
	{
		return $results->lazy();
	}

	/**
	 * Get the total count from a raw result returned by the engine.
	 */
	public function getTotalCount($results): int
	{
		return $results->count();
	}

	/**
	 * Flush all of the model's records from the engine.
	 */
	public function flush($model): void
	{
		// Not required for keyword search
	}

	/**
	 * Create a search index.
	 */
	public function createIndex($name, array $options = []): mixed
	{
		// Not required for keyword search
		return null;
	}

	/**
	 * Delete a search index.
	 */
	public function deleteIndex($name): mixed
	{
		// Not required for keyword search
		return null;
	}

	/**
	 * Perform the actual search query.
	 */
	protected function performSearch(Builder $builder, bool $applyLimit = true): EloquentBuilder
	{
		$model = $builder->model;

		if (! method_exists($model, 'getSearchableFields')) {
			throw new \RuntimeException(
				'Model must implement getSearchableFields() method to use keyword search.'
			);
		}

		$searchableFields = $model->getSearchableFields();
		if (empty($searchableFields)) {
			throw new \RuntimeException('No searchable fields defined in the model.');
		}

		$query = $model::query();

		$this->applyCallback($query, $builder->queryCallback);
		$this->applyCallback($query, $builder->callback, $builder, $builder->query);

		if (filled($builder->query)) {
			$query->where(function ($q) use ($searchableFields, $builder) {
				$searchTerms = $this->prepareSearchTerms($builder->query);

				foreach ($searchableFields as $field) {
					foreach ($searchTerms as $term) {
						// Use parameter binding to prevent SQL injection
						$q->orWhere($field, 'LIKE', $term);
					}
				}
			});
		}

		$softDelete = null;
		foreach ($builder->wheres as $where) {
			if ($where['field'] === '__soft_deleted') {
				$softDelete ??= $where['value'];

				continue;
			}

			$query->where($where['field'], $where['operator'], $where['value']);
		}

		// Scout removes its default marker when withTrashed() is requested.
		if (in_array(SoftDeletes::class, class_uses_recursive($model), true)) {
			if ($softDelete === 0) {
				$query->withoutTrashed();
			} elseif ($softDelete === 1) {
				$query->onlyTrashed();
			} elseif ($softDelete === null && config('scout.soft_delete', false)) {
				$query->withTrashed();
			}
		}

		// Apply where in clauses
		foreach ($builder->whereIns as $key => $values) {
			$query->whereIn($key, $values);
		}

		// Apply where not in clauses
		foreach ($builder->whereNotIns as $key => $values) {
			$query->whereNotIn($key, $values);
		}

		// Apply order
		foreach ($builder->orders as $order) {
			$query->orderBy($order['column'], $order['direction']);
		}

		if ($applyLimit && $builder->limit !== null) {
			$query->limit(max(0, (int) $builder->limit));
		}

		return $query;
	}

	private function applyCallback(EloquentBuilder $query, ?callable $callback, ...$arguments): void
	{
		if ($callback === null) {
			return;
		}

		$base = $query->getQuery();
		$start = count($base->wheres);
		$callback($query, ...$arguments);

		// Isolate each callback's OR conditions while retaining its joins and ordering.
		// The bindings already occupy the correct positions on the parent query.
		$group = $base->forNestedWhere();
		$group->wheres = array_splice($base->wheres, $start);
		$base->addNestedWhereQuery($group);
	}

	/**
	 * Get one page without exceeding the Scout builder's limit.
	 */
	protected function getLimitedPage(
		Builder $builder,
		EloquentBuilder $query,
		int $perPage,
		int $page,
		int $limit,
		bool $lookAhead = false
	): Collection {
		$offset = max(0, ($page - 1) * $perPage);
		$remaining = max(0, $limit - $offset);
		$pageLimit = min($remaining, $perPage + ($lookAhead ? 1 : 0));

		if ($pageLimit === 0) {
			return $builder->model->newCollection();
		}

		$query->offset($offset)->limit($pageLimit);

		return $query->get();
	}

	/**
	 * Prepare search terms with proper escaping.
	 */
	protected function prepareSearchTerms(string $query): array
	{
		// Escape special characters for LIKE queries
		$escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query);

		return [
			// Original search query with wildcards
			'%' . $escaped . '%',

			// Without spaces (for matching concatenated values)
			'%' . str_replace([' ', "\t", "\n", "\r"], '', $escaped) . '%',
		];
	}
}
