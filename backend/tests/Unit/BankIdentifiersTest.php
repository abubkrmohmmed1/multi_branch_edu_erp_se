<?php

namespace Tests\Unit;

use App\Services\Accounting\BankIdentifiers;
use PHPUnit\Framework\TestCase;

class BankIdentifiersTest extends TestCase
{
    public function test_digits_and_account_spaces_are_normalized_without_dropping_leading_zeroes(): void
    {
        $this->assertSame('00123456789', BankIdentifiers::reference(' ٠٠1۲٣٤٥۶٧٨٩ '));
        $this->assertSame('REF-0129', BankIdentifiers::referenceKey('ref-٠١۲۹'));
        $this->assertSame('1203000123450001', BankIdentifiers::accountNumber("١٢٠٣ ٠٠٠١\u{00A0}٢٣٤٥\u{202F}٠٠٠١"));
        $this->assertNull(BankIdentifiers::accountNumber('1203-0001-2345-0001'));
        $this->assertSame('0012345', BankIdentifiers::accountNumber('٠٠١٢٣٤٥'));
    }

    public function test_short_bankak_alias_is_an_exact_registered_positional_match_only(): void
    {
        $full = '1203 0001 2345 0001';
        $this->assertTrue(BankIdentifiers::matchesRegisteredBankakAccount('٠٠١٢٣٤٥', $full, '0012345'));
        $this->assertTrue(BankIdentifiers::matchesRegisteredBankakAccount('۱۲۰۳۰۰۰۱۲۳۴۵۰۰۰۱', $full, null));
        $this->assertFalse(BankIdentifiers::matchesRegisteredBankakAccount('12345', $full, '0012345'));
        $this->assertFalse(BankIdentifiers::matchesRegisteredBankakAccount('0012345', $full, null));
        $this->assertFalse(BankIdentifiers::matchesRegisteredBankakAccount('0001234', $full, '0001234'));
        $this->assertFalse(BankIdentifiers::matchesRegisteredBankakAccount('0012345', '1203 0001 2345 0002', '0012345'));
        $this->assertFalse(BankIdentifiers::matchesRegisteredBankakAccount('0012345', '1204 0001 2345 0001', '0012345'));
    }
}
