<?php

use App\Models\Import\BackgroundImportJob;

$factory->define(BackgroundImportJob::class, function (Faker\Generator $faker) {
    return [
        'account_id'       => factory(App\Models\Account\Account::class)->create()->id,
        'user_id'          => function (array $data) {
            return factory(App\Models\User\User::class)->create([
                'account_id' => $data['account_id'],
            ])->id;
        },
        'filename'         => $faker->word . '.csv',
        'storage_path'     => 'imports/1/' . $faker->uuid . '.csv',
        'file_hash'        => hash('sha256', $faker->uuid),
        'file_size'        => $faker->numberBetween(1024, 1024 * 1024),
        'total_rows'       => $faker->numberBetween(1, 500),
        'processed_rows'   => 0,
        'failed_rows'      => 0,
        'batch_size'       => 50,
        'status'           => BackgroundImportJob::STATUS_PENDING,
        'cancel_requested' => false,
        'errors'           => null,
        'started_at'       => null,
        'completed_at'     => null,
    ];
});
