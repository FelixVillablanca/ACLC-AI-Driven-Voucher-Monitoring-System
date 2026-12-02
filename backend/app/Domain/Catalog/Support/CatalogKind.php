<?php

namespace App\Domain\Catalog\Support;

use App\Models\CompanyBank;
use App\Models\PayeeType;
use App\Models\VoucherCategory;
use App\Models\VoucherType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The 4 lists an Admin configures on the Categories page (decided 2026-11-22: one page, tabs; banks added 2026-11-29):
 *   categories      voucher_categories  name, code, description, active / deactivated
 *   voucher_types   voucher_types       name
 *   payee_types     payee_types         name
 *   banks           company_banks       name, code (short name)
 * Each list is per company. Categories also have built-in ones (company_id NULL) that every
 * company sees; Admins can't change those.
 *
 * "In use" = how many vouchers point at the item. A used category / type can't be deleted (the vouchers would
 * lose it): rename it, or (categories) deactivate it instead. A BANK can always be deleted: vouchers, payees and
 * cheques keep the bank's name as text, so its count is only shown ("used by 12 vouchers").
 */
final class CatalogKind
{
    public const KINDS = ['categories', 'voucher_types', 'payee_types', 'banks'];

    private const CONFIG = [
        'categories' => ['model' => VoucherCategory::class, 'table' => 'voucher_categories', 'fk' => 'category_id', 'label' => 'category',
            'fields' => ['name', 'code', 'description']],
        'voucher_types' => ['model' => VoucherType::class, 'table' => 'voucher_types', 'fk' => 'voucher_type_id', 'label' => 'voucher type',
            'fields' => ['name']],
        'payee_types' => ['model' => PayeeType::class, 'table' => 'payee_types', 'fk' => 'payee_type_id', 'label' => 'payee type',
            'fields' => ['name']],
        'banks' => ['model' => CompanyBank::class, 'table' => 'company_banks', 'fk' => null, 'label' => 'bank',
            'fields' => ['name', 'code']],
    ];

    public function __construct(public readonly string $kind)
    {
        if (! isset(self::CONFIG[$kind])) {
            throw new \InvalidArgumentException("Unknown catalog kind {$kind}");
        }
    }

    public function table(): string
    {
        return self::CONFIG[$this->kind]['table'];
    }

    public function label(): string
    {
        return self::CONFIG[$this->kind]['label'];
    }

    /** @return list<string> what the Admin can type for this list */
    public function fields(): array
    {
        return self::CONFIG[$this->kind]['fields'];
    }

    /** Categories only: active / deactivated, and built-in ones (company_id NULL) */
    public function hasDetails(): bool
    {
        return $this->kind === 'categories';
    }

    /** Banks: vouchers keep the name as text, so a used bank can still be deleted */
    public function blocksDeleteWhenUsed(): bool
    {
        return self::CONFIG[$this->kind]['fk'] !== null;
    }

    /** @return Builder<Model> */
    public function query(): Builder
    {
        return (self::CONFIG[$this->kind]['model'])::query();
    }

    /** The company's own items (+ built-in categories), each with vouchers_count. */
    public function listFor(int $companyId): Builder
    {
        $table = $this->table();
        $fk = self::CONFIG[$this->kind]['fk'];
        $count = $fk === null
            // banks: matched by name inside the company (letter case ignored by the collation)
            ? DB::table('vouchers')->selectRaw('COUNT(*)')->whereColumn('vouchers.company_id', "{$table}.company_id")
                ->whereColumn('vouchers.bank_name', "{$table}.name")
            : DB::table('vouchers')->selectRaw('COUNT(*)')->whereColumn("vouchers.{$fk}", "{$table}.id");

        return $this->query()
            ->where(fn (Builder $q) => $this->hasDetails()
                ? $q->where("{$table}.company_id", $companyId)->orWhereNull("{$table}.company_id")
                : $q->where("{$table}.company_id", $companyId))
            ->select("{$table}.*")
            ->selectSub($count, 'vouchers_count')
            ->orderByRaw("{$table}.company_id IS NULL") // the company's own first, built-in after
            ->orderBy("{$table}.name");
    }

    /** One of the company's OWN items (never a built-in one), or 404. */
    public function findOwn(int $companyId, int $id): Model
    {
        return $this->query()->where('company_id', $companyId)->findOrFail($id);
    }

    public function usage(Model $item): int
    {
        $fk = self::CONFIG[$this->kind]['fk'];

        return $fk === null
            ? DB::table('vouchers')->where('company_id', $item->company_id)->where('bank_name', $item->name)->count()
            : DB::table('vouchers')->where($fk, $item->id)->count();
    }
}
