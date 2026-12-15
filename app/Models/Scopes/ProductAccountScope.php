<?php

namespace App\Models\Scopes;

use App\Support\AccountContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Products do not have an account_id column. They are owned by the account of
 * their account_user, and may also be shared through the account_product pivot.
 */
class ProductAccountScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $accountId = AccountContext::id();

        if ($accountId === null) {
            return;
        }

        $productId = $model->qualifyColumn('id');
        $accountUserId = $model->qualifyColumn('account_user_id');

        $builder->where(function (Builder $query) use ($accountId, $productId, $accountUserId): void {
            $query->whereIn($accountUserId, function ($subquery) use ($accountId): void {
                $subquery->select('id')
                    ->from('account_user')
                    ->where('account_id', $accountId);
            })->orWhereExists(function ($subquery) use ($accountId, $productId): void {
                $subquery->selectRaw('1')
                    ->from('account_product')
                    ->where('account_product.account_id', $accountId)
                    ->whereColumn('account_product.product_id', $productId);
            });
        });
    }
}
