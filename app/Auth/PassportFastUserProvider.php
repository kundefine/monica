<?php

namespace App\Auth;

use Illuminate\Auth\EloquentUserProvider;

class PassportFastUserProvider extends EloquentUserProvider
{
    public function retrieveById($identifier)
    {
        $model = $this->createModel();

        return $this->newModelQuery($model)
            ->withoutEagerLoads()
            ->where($model->getAuthIdentifierName(), $identifier)
            ->first();
    }
}
