<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PasswordHashingTest extends TestCase
{
    public function test_arabic_passwords_differing_after_byte_72_remain_distinct(): void
    {
        // Lower test cost only; exercise the real configured algorithm, never a fake hasher.
        config()->set('hashing.argon.memory', 1024);
        config()->set('hashing.argon.time', 1);
        $prefix = str_repeat('قيصر', 12);
        $original = $prefix.' طريق أول';
        $different = $prefix.' طريق ثان';
        $hash = Hash::make($original);

        $this->assertSame('argon2id', password_get_info($hash)['algoName']);
        $this->assertTrue(Hash::check($original, $hash));
        $this->assertFalse(Hash::check($different, $hash));
    }

    public function test_password_spaces_and_unicode_bytes_are_not_normalized_or_trimmed(): void
    {
        config()->set('hashing.argon.memory', 1024);
        config()->set('hashing.argon.time', 1);
        $password = '  رحلة القيصر بأمان  ';
        $hash = Hash::make($password);

        $this->assertTrue(Hash::check($password, $hash));
        $this->assertFalse(Hash::check(trim($password), $hash));
        $this->assertFalse(Hash::check(str_replace('بأمان', 'بأمان', $password), $hash));
    }
}
