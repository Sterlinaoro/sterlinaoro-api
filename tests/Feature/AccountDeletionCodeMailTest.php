<?php

namespace Tests\Feature;

use App\Mail\AccountDeletionCodeMail;
use App\Mail\LoginCodeMail;
use Tests\TestCase;

class AccountDeletionCodeMailTest extends TestCase
{
    public function test_subject_is_the_approved_one_and_differs_from_the_login_mail(): void
    {
        // S-06 (testo approvato il 9/12).
        $mail = new AccountDeletionCodeMail('123456');

        $mail->assertHasSubject('Il tuo codice per cancellare l\'account SterlinaOro');
        $this->assertNotSame((new LoginCodeMail('123456'))->envelope()->subject, $mail->envelope()->subject);
    }

    public function test_body_is_the_approved_one_alla_lettera(): void
    {
        // S-07 (testo approvato il 9/12).
        $expected = "Hai chiesto di cancellare l'account SterlinaOro collegato a questo indirizzo email.\n\n"
            ."Il codice è: 123456\n\n"
            ."Vale 10 minuti. Inseriscilo nella pagina di cancellazione per confermare. La cancellazione è definitiva.\n\n"
            ."Se non l'hai chiesto tu, ignora questa email: l'account non verrà cancellato.";

        $this->assertSame($expected, trim((new AccountDeletionCodeMail('123456'))->render()));
    }
}
