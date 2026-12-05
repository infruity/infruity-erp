<?php

namespace Tests\Feature;

use App\Http\Middleware\DeleteOnlyForMaster;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PosTrialDeleteTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // The middleware asks for the account's role; this one holds none, so it is no Administrator.
        config(['database.default' => 'trial_test', 'database.connections.trial_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        Schema::create('role', fn (Blueprint $t) => $t->integer('id_role'));
        Schema::create('role_user', function (Blueprint $t) { $t->increments('id_ru'); $t->integer('id_user'); $t->integer('id_role'); });
    }

    private function deleteAs(string $routeName, bool $trial): int
    {
        config(['features.pos_trial_full_delete' => $trial]);
        Route::delete('/_trial/' . $routeName, fn () => 'ok')->middleware(DeleteOnlyForMaster::class)->name($routeName);
        $user = (new User())->forceFill(['id_user' => 9, 'email' => 'kasir@example.test']);

        return $this->actingAs($user)->deleteJson('/_trial/' . $routeName)->status();
    }

    public function test_trial_mode_is_off_unless_switched_on(): void
    {
        $this->assertSame(403, $this->deleteAs('pos.destroy', false));
    }

    public function test_trial_mode_opens_deleting_a_sale_to_other_accounts(): void
    {
        $this->assertSame(200, $this->deleteAs('pos.destroy', true));
    }

    public function test_trial_mode_opens_nothing_else(): void
    {
        $this->assertSame(403, $this->deleteAs('production.destroy', true));
    }
}
