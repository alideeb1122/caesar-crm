<?php

namespace Tests\Unit;

use App\Identity\AccountName;
use PHPUnit\Framework\TestCase;

class AccountNameTest extends TestCase
{
    public function test_arabic_screens_prefix_the_honorific_once_and_english_screens_keep_the_name(): void
    {
        $this->assertSame('أ. نور سلوم', AccountName::display('نور سلوم', 'Nour Salloum', 'ar'));
        $this->assertSame('Nour Salloum', AccountName::display('نور سلوم', 'Nour Salloum', 'en'));
        $this->assertSame('أ. نور', AccountName::display('أ. نور', null, 'ar'), 'An already prefixed name is not prefixed twice.');
        $this->assertSame('أ.نور', AccountName::display('أ.نور', null, 'ar'));
        $this->assertSame('أ. نور', AccountName::honorific('  نور ', 'ar'));
    }

    public function test_each_locale_falls_back_to_the_other_stored_name_and_blank_stays_blank(): void
    {
        $this->assertSame('أ. Nour', AccountName::display('', 'Nour', 'ar'));
        $this->assertSame('نور', AccountName::display('نور', '  ', 'en'));
        foreach ([[null, null], ['', ''], ['  ', null]] as [$ar, $en]) {
            $this->assertSame('', AccountName::display($ar, $en, 'ar'));
            $this->assertSame('', AccountName::display($ar, $en, 'en'));
        }
        $this->assertSame('', AccountName::honorific(null, 'ar'));
    }
}
