<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchFoundation\Models\Relations;

use App\Support\Database\SqlExpressions;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;

/**
 * BelongsToMany whose related pivot key is a text column holding numeric ids
 * (e.g. keyword_meta.meta_value). MySQL compares bigint = varchar implicitly;
 * PostgreSQL has no bigint = text operator, so the join casts the pivot value
 * there (non-numeric values never match). Other drivers keep the stock join.
 */
final class TextPivotKeyBelongsToMany extends BelongsToMany
{
    protected function performJoin($query = null)
    {
        $query = $query ?: $this->query;
        $connection = $query->getConnection();
        if ($connection->getDriverName() !== 'pgsql') {
            return parent::performJoin($query);
        }

        $pivotKey = $connection->getQueryGrammar()->wrap($this->getQualifiedRelatedPivotKeyName());
        $query->join($this->table, function (JoinClause $join) use ($pivotKey, $connection): void {
            $join->on($this->getQualifiedRelatedKeyName(), '=', new Expression(SqlExpressions::castUnsigned($pivotKey, $connection->getName())));
        });

        return $this;
    }
}
