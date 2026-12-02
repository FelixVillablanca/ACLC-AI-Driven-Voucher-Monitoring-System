<?php

namespace App\Domain\AI\Classification;

/**
 * The words the category model reads about a voucher: payee, description, purpose and every line item.
 * The SAME function builds the text for training (past vouchers) and for a suggestion (the form being typed),
 * otherwise the model would learn from one kind of text and be asked about another.
 * No amounts, numbers of accounts or TINs: only words.
 */
class VoucherText
{
    /** @param  iterable<string|null>  $lineDescriptions */
    public static function of(?string $payee, ?string $description, ?string $purpose, iterable $lineDescriptions = []): string
    {
        $parts = [$payee, $description, $purpose];
        foreach ($lineDescriptions as $line) {
            $parts[] = $line;
        }

        $text = implode(' . ', array_filter(array_map(fn ($p) => trim((string) $p), $parts), fn ($p) => $p !== ''));

        return mb_substr($text, 0, 5000);
    }
}
