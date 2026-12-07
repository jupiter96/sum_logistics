<?php

namespace Tests\Feature\Statistics;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * An in-memory SQLite database in place of the app's MySQL connection, with the columns of
 * database.mmd that the dashboard statistics read.
 */
trait BuildsStatisticsDatabase
{
    protected function useStatisticsDatabase(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('These tests run the statistics queries on SQLite (pdo_sqlite).');
        }

        foreach (['mysql', 'sandbox'] as $name) {
            config(["database.connections.{$name}" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
            DB::purge($name);
        }

        $tables = [
            'companies'        => fn (Blueprint $t) => $t->string('currency')->nullable(),
            'orders'           => function (Blueprint $t) {
                $t->string('company_uuid')->nullable();
                $t->string('status')->nullable();
                $t->boolean('dispatched')->default(false);
                $t->boolean('started')->default(false);
                $t->string('customer_uuid')->nullable();
                $t->string('customer_type')->nullable();
                $t->string('payload_uuid')->nullable();
                $t->string('transaction_uuid')->nullable();
                $t->string('purchase_rate_uuid')->nullable();
            },
            'transactions'     => function (Blueprint $t) {
                $t->string('company_uuid')->nullable();
                $t->string('description')->nullable();
                $t->string('type')->nullable();
                $t->string('status')->nullable();
                $t->integer('amount')->nullable();
                $t->string('currency')->nullable();
                $t->string('gateway')->nullable();
                $t->string('payment_method')->nullable();
                $t->string('payment_method_brand')->nullable();
                $t->string('payment_method_last4')->nullable();
                $t->string('customer_uuid')->nullable();
                $t->string('payer_uuid')->nullable();
                $t->string('direction')->nullable();
            },
            'ledger_invoices'  => function (Blueprint $t) {
                $t->string('company_uuid')->nullable();
                $t->string('number')->nullable();
                $t->string('customer_uuid')->nullable();
                $t->date('date')->nullable();
                $t->date('due_date')->nullable();
                $t->integer('total_amount')->nullable();
                $t->integer('amount_paid')->nullable();
                $t->integer('balance')->nullable();
                $t->string('currency')->nullable();
                $t->string('status')->nullable();
            },
            'users'            => function (Blueprint $t) {
                $t->string('name')->nullable();
                $t->string('email')->nullable();
                $t->string('phone')->nullable();
                $t->string('type')->nullable();
                $t->string('status')->nullable();
                $t->string('last_login')->nullable();
            },
            'company_users'    => function (Blueprint $t) {
                $t->string('company_uuid')->nullable();
                $t->string('user_uuid')->nullable();
                $t->string('status')->nullable();
            },
            'contacts'         => fn (Blueprint $t) => $t->string('name')->nullable(),
            'vendors'          => fn (Blueprint $t) => $t->string('name')->nullable(),
            'payloads'         => function (Blueprint $t) {
                $t->string('pickup_uuid')->nullable();
                $t->string('dropoff_uuid')->nullable();
            },
            'places'           => function (Blueprint $t) {
                $t->string('name')->nullable();
                $t->string('street1')->nullable();
                $t->string('city')->nullable();
                $t->string('province')->nullable();
                $t->string('postal_code')->nullable();
                $t->string('country')->nullable();
            },
            'purchase_rates'   => fn (Blueprint $t) => $t->string('service_quote_uuid')->nullable(),
            'service_quotes'   => function (Blueprint $t) {
                $t->integer('amount')->nullable();
                $t->string('currency')->nullable();
            },
            'permissions'      => function (Blueprint $t) {
                $t->string('name');
                $t->string('guard_name')->nullable();
                $t->string('service')->nullable();
            },
        ];

        foreach ($tables as $table => $columns) {
            Schema::connection('mysql')->create($table, function (Blueprint $t) use ($columns) {
                $t->increments('id');
                $t->string('uuid')->nullable();
                $t->string('public_id')->nullable();
                $columns($t);
                $t->timestamp('created_at')->nullable();
                $t->timestamp('updated_at')->nullable();
                $t->timestamp('deleted_at')->nullable();
            });
        }
    }

    /**
     * Inserts a row and returns its uuid.
     */
    protected function row(string $table, array $values): string
    {
        $values['uuid'] ??= (string) Str::uuid();
        DB::connection('mysql')->table($table)->insert($values);

        return $values['uuid'];
    }
}
