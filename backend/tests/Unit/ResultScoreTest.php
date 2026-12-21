<?php

namespace Tests\Unit;

use App\Services\Academics\ResultScore;
use PHPUnit\Framework\TestCase;

final class ResultScoreTest extends TestCase
{
    public function test_exact_decimal_scores_and_arabic_input(): void
    {
        foreach ([['0', 0, '0'], ['79.05', 7905, '79.05'], [' ١٥٫٥ ', 1550, '15.5'], ['۲۰', 2000, '20'], [4.1, 410, '4.1'], [6, 600, '6']] as [$input, $raw, $display]) {
            $this->assertSame($raw, ResultScore::hundredths($input));
            $this->assertSame($display, ResultScore::display($raw));
        }
    }

    public function test_missing_or_invalid_is_not_converted_to_zero(): void
    {
        foreach ([null, false, [], '', '  ', 'abc', '1.001', '-1', '1e2', '14,5', '1000000'] as $input) {
            $this->assertNull(ResultScore::hundredths($input));
        }
    }
}
