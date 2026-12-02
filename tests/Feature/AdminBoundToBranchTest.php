<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Modules\Master\Entities\Branch;
use Modules\Master\Entities\UserBranch;
use Tests\Support\QaFixtures;
use Tests\TestCase;

/**
 * Administrator is an access template, not "every branch": an account sees the branches it is bound to
 * in user_branch. An Administrator bound to no branch keeps seeing all of them, so it is not locked out.
 * Run: php vendor/bin/phpunit -c phpunit.mysql.xml --filter AdminBoundToBranchTest
 */
class AdminBoundToBranchTest extends TestCase
{
    use QaFixtures;

    private int $gkb;
    private int $gba;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireMysqlTestDatabase();
        $this->rememberCommittedBaseline();
        $this->gkb = $this->makeBranch('GKB');
        $this->gba = $this->makeBranch('GBA');
    }

    protected function tearDown(): void
    {
        $this->cleanCommittedRows();
        parent::tearDown();
    }

    private function actAsAdmin(array $branches)
    {
        $this->actAsRole($this->makeUser($this->superAdminRoleId(), [], $branches), 1);
    }

    private function allBranchIds(): array
    {
        return Branch::query()->withoutGlobalScope('userBranch')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function test_administrator_bound_to_one_branch_sees_only_that_branch(): void
    {
        $this->actAsAdmin([$this->gba]);

        $this->assertSame([$this->gba], array_map('intval', UserBranch::getUserBranch()));
        $this->assertSame([$this->gba], Branch::pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->assertFalse(UserBranch::seesAllBranches());
    }

    public function test_administrator_bound_to_both_branches_gets_both(): void
    {
        $this->actAsAdmin([$this->gkb, $this->gba]);

        $this->assertEqualsCanonicalizing([$this->gkb, $this->gba], array_map('intval', UserBranch::getUserBranch()));
        $this->assertFalse(UserBranch::isUnrestricted());
    }

    public function test_administrator_bound_to_no_branch_is_not_locked_out(): void
    {
        $this->actAsAdmin([]);

        $this->assertTrue(UserBranch::isUnrestricted());
        $this->assertTrue(UserBranch::seesAllBranches());
        $this->assertEqualsCanonicalizing($this->allBranchIds(), array_map('intval', UserBranch::getUserBranch()));
    }

    public function test_other_role_without_branch_sees_nothing(): void
    {
        $role = $this->makeRole('Crew');
        $this->actAsRole($this->makeUser($role, [], []), $role);

        $this->assertSame([], UserBranch::getUserBranch());
        $this->assertFalse(UserBranch::seesAllBranches());
    }

    public function test_transfer_form_offers_own_branch_as_source_and_other_as_destination(): void
    {
        $this->actAsAdmin([$this->gba]);

        $response = $this->get(route('transfer-pengirim.create'));

        $response->assertOk();
        $config = $response->viewData('branches')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertSame([$this->gba], $config);
        $destinations = $response->viewData('destinations')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertContains($this->gkb, $destinations);
    }

    public function test_transfer_cannot_be_sent_from_a_branch_the_account_is_not_bound_to(): void
    {
        $this->actAsAdmin([$this->gba]);
        $product = $this->makeProduct('Apel');
        $this->giveStock($product, $this->gkb, 10);

        $this->postJson(route('transfer.save-transaction'), [
            'branch_id' => $this->gkb, 'branch_destination_id' => $this->gba, 'date' => date('Y-m-d'),
            'items' => [['id' => $product, 'qty' => 1, 'price' => 1000, 'total_input' => 1000]],
            'total' => 1000, 'subtotal' => 1000, 'status' => 'pending',
        ])->assertForbidden();
    }
}
