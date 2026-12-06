<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class PosDeliveryScheduleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'address_test', 'database.connections.address_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        Schema::create('users', fn (Blueprint $t) => [$t->integer('id_user')->primary(), $t->string('nm_user'), $t->string('email')->nullable()]);
        Schema::create('role', fn (Blueprint $t) => $t->integer('id_role')->primary());
        Schema::create('role_user', fn (Blueprint $t) => [$t->increments('id_ru'), $t->integer('id_user'), $t->integer('id_role'), $t->timestamps()]);
        Schema::create('role_menu', fn (Blueprint $t) => [$t->increments('id_rm'), $t->integer('id_role'), $t->string('permission')]);
        Schema::create('user_permissions', fn (Blueprint $t) => [$t->increments('id'), $t->integer('id_user'), $t->string('permission'), $t->boolean('is_allowed'), $t->timestamps()]);
        Schema::create('user_branch', fn (Blueprint $t) => [$t->integer('user_id'), $t->integer('branch_id')]);
        Schema::create('branch', fn (Blueprint $t) => [$t->integer('id')->primary(), $t->string('name')]);
        Schema::create('customer', fn (Blueprint $t) => [$t->integer('id')->primary(), $t->string('name'), $t->text('address')->nullable(), $t->string('whatsapp')->nullable()]);
        Schema::create('customer_address', fn (Blueprint $t) => [$t->increments('id'), $t->integer('customer_id'), $t->text('address')]);
        Schema::create('pos_transaction', fn (Blueprint $t) => [$t->increments('id'), $t->integer('branch_id'), $t->integer('customer_id')->nullable(), $t->string('status'), $t->text('ongkir_address')->nullable(), $t->date('ongkir_date')->nullable(), $t->time('ongkir_time')->nullable(), $t->timestamps(), $t->softDeletes()]);
        (require database_path('migrations/2026_11_16_210000_create_pos_delivery_addresses.php'))->up();
        DB::table('users')->insert(['id_user' => 7, 'nm_user' => 'Kasir', 'email' => 'master@infruity.com']);
        DB::table('role')->insert(['id_role' => 2]);
        DB::table('role_user')->insert(['id_user' => 7, 'id_role' => 2]);
        DB::table('role_menu')->insert(['id_role' => 2, 'permission' => 'pos.payment']);
        DB::table('user_branch')->insert(['user_id' => 7, 'branch_id' => 1]);
        DB::table('branch')->insert([['id' => 1, 'name' => 'Cabang'], ['id' => 2, 'name' => 'Lain']]);
        DB::table('customer')->insert(['id' => 10, 'name' => 'Pelanggan']);
        DB::table('pos_transaction')->insert([
            ['id' => 1, 'branch_id' => 1, 'customer_id' => null, 'status' => 'draft'],
            ['id' => 2, 'branch_id' => 1, 'customer_id' => null, 'status' => 'draft'],
            ['id' => 3, 'branch_id' => 2, 'customer_id' => null, 'status' => 'draft'],
            ['id' => 4, 'branch_id' => 1, 'customer_id' => 10, 'status' => 'draft'],
            ['id' => 5, 'branch_id' => 1, 'customer_id' => 10, 'status' => 'draft'],
        ]);
        $this->actingAs(User::findOrFail(7));
    }

    private function save(int $id, array $body)
    {
        return $this->postJson("/pos/payment/$id/schedule", $body);
    }

    private function schedule(int $id): array
    {
        $row = DB::table('pos_transaction')->where('id', $id)->first();
        return [$row->ongkir_date ? substr($row->ongkir_date, 0, 10) : null, $row->ongkir_time];
    }

    public function test_schedule_is_saved_and_can_be_cleared(): void
    {
        $this->save(1, ['ongkir_date' => '2026-11-30', 'ongkir_time' => '14:30'])->assertOk();
        $this->assertSame(['2026-11-30', '14:30'], $this->schedule(1));
        $this->save(1, ['ongkir_date' => '2026-12-01', 'ongkir_time' => null])->assertOk();
        $this->assertSame(['2026-12-01', null], $this->schedule(1));
        $this->save(1, ['ongkir_date' => null, 'ongkir_time' => null])->assertOk();
        $this->assertSame([null, null], $this->schedule(1));
    }

    public function test_invalid_schedule_is_refused(): void
    {
        $this->save(1, ['ongkir_time' => '14:30'])->assertUnprocessable();
        $this->save(1, ['ongkir_date' => '30/11/2026'])->assertUnprocessable();
        $this->save(1, ['ongkir_date' => '0002-11-30'])->assertUnprocessable();
        $this->save(1, ['ongkir_date' => '2026-11-30', 'ongkir_time' => '25:00'])->assertUnprocessable();
        $this->assertSame([null, null], $this->schedule(1));
    }

    public function test_schedule_of_a_paid_or_other_branch_sale_cannot_change(): void
    {
        DB::table('pos_transaction')->where('id', 2)->update(['status' => 'paid']);
        $this->save(2, ['ongkir_date' => '2026-11-30'])->assertUnprocessable();
        $this->save(3, ['ongkir_date' => '2026-11-30'])->assertNotFound();
        $this->assertSame([null, null], $this->schedule(2));
        $this->assertSame([null, null], $this->schedule(3));
    }

    public function test_schedule_requires_the_payment_permission(): void
    {
        DB::table('role_menu')->delete();
        $this->save(1, ['ongkir_date' => '2026-11-30'])->assertForbidden();
        $this->assertSame([null, null], $this->schedule(1));
    }
}
