<?php

namespace Tests\Feature;

use Tests\TestCase;

/** The login page must not show text that came in through the logout address: anyone can send such a link. */
class LogoutMessageTest extends TestCase
{
    public function test_logout_shows_only_the_fixed_message(): void
    {
        $this->get('/auth/logout')->assertRedirect('auth/login')->assertSessionHas('error', 'Anda keluar Aplikasi');
    }

    public function test_text_in_the_logout_address_is_not_accepted(): void
    {
        $this->get('/auth/logout/Akun%20diblokir')->assertNotFound()->assertSessionMissing('error');
        $this->get('/logout/Akun%20diblokir')->assertNotFound();
    }
}
