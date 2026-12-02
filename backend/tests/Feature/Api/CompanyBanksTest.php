<?php

namespace Tests\Feature\Api;

use App\Models\Company;
use App\Models\PayeeType;
use App\Models\User;
use App\Models\VoucherCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Bank dropdowns (user decisions 2026-11-29): every bank field (voucher Bank transfer, saved payee, cheque) picks
 * from the company's bank list, kept by its Admin. An old record may keep a bank typed before the list existed.
 *
 * Run:  php artisan test --filter=CompanyBanksTest
 */
class CompanyBanksTest extends TestCase
{
    use RefreshDatabase;

    private Company $apex;

    private Company $north;

    private User $clerk;

    private int $category;

    private int $payeeType;

    protected function setUp(): void
    {
        parent::setUp();
        $this->apex = Company::factory()->create(['name' => 'Apex']);
        $this->north = Company::factory()->create(['name' => 'Northfield']);
        $this->clerk = User::factory()->create(['company_id' => $this->apex->id]);
        $this->clerk->accessibleCompanies()->attach($this->apex->id, ['granted_status' => 'accepted']);
        $this->category = VoucherCategory::create(['company_id' => $this->apex->id, 'name' => 'Utilities'])->id;
        $this->payeeType = PayeeType::create(['company_id' => $this->apex->id, 'name' => 'Supplier'])->id;
    }

    private function api(string $method, string $uri, array $data = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->clerk)->json($method, '/api/v1'.$uri, $data, ['X-Company-ID' => (string) $this->apex->id]);
    }

    private function draft(array $overrides = []): array
    {
        return array_merge([
            'category_id' => $this->category, 'payment_method' => 'bank', 'payee_name' => 'Acme', 'line_items' => [],
            'bank_account_name' => 'Acme Corp', 'bank_account_number' => '0012-3456-78',
        ], $overrides);
    }

    public function test_the_bank_list_is_the_companys_own_and_comes_with_the_forms(): void
    {
        $this->withBanks($this->apex, 'Metrobank', 'BDO Unibank');
        $this->withBanks($this->north, 'Northern Bank');

        $this->api('GET', '/banks')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'BDO Unibank')->assertJsonPath('data.1.name', 'Metrobank');
        $this->api('GET', '/vouchers/form-options')->assertJsonCount(2, 'data.banks');
        $this->api('GET', '/payees')->assertJsonCount(2, 'meta.counts.banks');

        // officers and supervisors read it too (they record cheque numbers); Admins don't use this one
        $officer = User::factory()->officer()->create(['company_id' => $this->apex->id]);
        $officer->accessibleCompanies()->attach($this->apex->id, ['granted_status' => 'accepted']);
        $this->api('GET', '/banks', as: $officer)->assertOk()->assertJsonCount(2, 'data');
        $this->api('GET', '/banks', as: User::factory()->admin()->create(['company_id' => $this->apex->id]))->assertForbidden();
    }

    public function test_a_voucher_bank_must_be_on_the_list(): void
    {
        $this->api('POST', '/vouchers', $this->draft(['bank_name' => 'BDO Unibank']))
            ->assertUnprocessable()->assertJsonPath('errors.bank_name.0', 'Your Admin hasn’t added any banks yet. Ask them to add your banks first.');

        $this->withBanks($this->apex, 'BDO Unibank');
        $this->withBanks($this->north, 'Northern Bank');
        $this->api('POST', '/vouchers', $this->draft(['bank_name' => 'Northern Bank'])) // another company's bank
            ->assertUnprocessable()->assertJsonPath('errors.bank_name.0', 'Choose a bank from your company’s list. If it’s missing, ask your Admin to add it.');
        $this->api('POST', '/vouchers', $this->draft(['bank_name' => 'bdo unibank']))->assertCreated(); // letter case ignored
        // cash / cheque vouchers carry no bank at all
        $this->api('POST', '/vouchers', $this->draft(['payment_method' => 'cash', 'bank_name' => null]))->assertCreated();
    }

    public function test_an_old_voucher_keeps_its_typed_bank_until_it_is_changed(): void
    {
        $this->withBanks($this->apex, 'BDO Unibank');
        $id = DB::table('vouchers')->insertGetId([
            'voucher_number' => 'DRAFT-OLD1', 'company_id' => $this->apex->id, 'created_by' => $this->clerk->id, 'category_id' => $this->category,
            'payee_name' => 'Acme', 'payment_method' => 'bank', 'bank_name' => 'BPI Ayala', 'amount' => '0.00', 'status' => 'draft',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->api('PATCH', "/vouchers/{$id}", $this->draft(['bank_name' => 'BPI Ayala']))->assertOk(); // unchanged = fine
        $this->api('PATCH', "/vouchers/{$id}", $this->draft(['bank_name' => 'Landbank']))->assertUnprocessable()->assertJsonValidationErrors('bank_name');
        $this->api('PATCH', "/vouchers/{$id}", $this->draft(['bank_name' => 'BDO Unibank']))->assertOk();
        $this->assertDatabaseHas('vouchers', ['id' => $id, 'bank_name' => 'BDO Unibank']);
    }

    public function test_a_payee_bank_must_be_on_the_list(): void
    {
        $this->withBanks($this->apex, 'BDO Unibank');
        $payee = ['name' => 'Acme Corp', 'payee_type_id' => $this->payeeType, 'default_payment_method' => 'bank'];

        $this->api('POST', '/payees', $payee + ['bank_name' => 'Landbank'])->assertUnprocessable()->assertJsonValidationErrors('bank_name');
        $this->api('POST', '/payees', $payee + ['bank_name' => 'BDO Unibank'])->assertCreated();
    }
}
