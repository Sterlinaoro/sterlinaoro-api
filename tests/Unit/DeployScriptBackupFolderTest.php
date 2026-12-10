<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * S12: la cartella dei backup del rilascio WordPress sta sotto uploads (raggiungibile via web): lo script la
 * protegge ogni volta che la usa. Qui solo prove statiche e la funzione di protezione eseguita su una cartella
 * temporanea; lo script intero non gira mai (agisce sul WordPress di produzione).
 */
class DeployScriptBackupFolderTest extends TestCase
{
    private const SCRIPT = __DIR__.'/../../wordpress/deploy/sto-n52-deploy.sh';

    private function script(): string
    {
        return (string) file_get_contents(self::SCRIPT);
    }

    public function test_script_passes_bash_syntax_check(): void
    {
        $out = [];
        exec('bash -n '.escapeshellarg(self::SCRIPT).' 2>&1', $out, $code);

        $this->assertSame(0, $code, implode("\n", $out));
    }

    public function test_the_folder_is_protected_before_a_backup_is_written_and_on_rollback(): void
    {
        $s = $this->script();

        $this->assertStringContainsString('Require all denied', $s);
        $this->assertStringContainsString('index.html', $s);

        // Ogni punto che usa la cartella chiama prima la protezione.
        $this->assertSame(2, substr_count($s, "\nproteggi_backup\n") + substr_count($s, "\n\tproteggi_backup\n"));
        $this->assertLessThan(strpos($s, 'mkdir -p "$B/files"'), strpos($s, 'proteggi_backup', strpos($s, 'TS=$(date')));
    }

    public function test_protection_function_creates_folder_htaccess_and_index_without_overwriting(): void
    {
        $s = $this->script();
        $this->assertSame(1, preg_match('/^proteggi_backup\(\) \{.*?^\}$/ms', $s, $m), 'funzione proteggi_backup mancante');

        $tmp = sys_get_temp_dir().'/sto-deploy-test-'.bin2hex(random_bytes(4));
        mkdir($tmp, 0777, true);
        // Su Windows escapeshellarg toglie le virgolette: lo snippet passa da un file.
        $snippet = $tmp.'/prova.sh';
        file_put_contents($snippet, 'WPC="$1"'."\n".$m[0]."\nproteggi_backup\nproteggi_backup\n");
        $cmd = 'bash '.escapeshellarg($snippet).' '.escapeshellarg($tmp).' 2>&1';
        exec($cmd, $out, $code);

        $dir = $tmp.'/uploads/sto-backups';
        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertSame("Require all denied\n", file_get_contents($dir.'/.htaccess'));
        $this->assertSame('', file_get_contents($dir.'/index.html'));

        // Un .htaccess già presente non si sovrascrive.
        file_put_contents($dir.'/.htaccess', "gia presente\n");
        exec($cmd, $out, $code);
        $this->assertSame("gia presente\n", file_get_contents($dir.'/.htaccess'));

        @unlink($snippet);
        @unlink($dir.'/.htaccess');
        @unlink($dir.'/index.html');
        @rmdir($dir);
        @rmdir($tmp.'/uploads');
        @rmdir($tmp);
    }
}
