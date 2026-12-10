<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * S12 (R48): i backup del rilascio WordPress stanno in ~/sto-backups/<ambiente>/, fuori da public_html: sotto uploads il
 * server web serve i file statici senza leggere .htaccess. La prova lancia lo script su una HOME temporanea (mai sul
 * server): apply e rollback con un file di testo.
 */
class DeployScriptBackupFolderTest extends TestCase
{
    private const SCRIPT = __DIR__.'/../../wordpress/deploy/sto-n52-deploy.sh';

    private string $home = '';

    protected function setUp(): void
    {
        parent::setUp();
        exec('bash -c "echo ok" 2>&1', $out, $code);
        if ($code !== 0) {
            $this->markTestSkipped('bash non disponibile');
        }
    }

    protected function tearDown(): void
    {
        if ($this->home !== '' && is_dir($this->home)) {
            $this->rimuovi($this->home);
        }
        parent::tearDown();
    }

    private function rimuovi(string $dir): void
    {
        foreach (scandir($dir) as $voce) {
            if ($voce === '.' || $voce === '..') {
                continue;
            }
            is_dir("$dir/$voce") && ! is_link("$dir/$voce") ? $this->rimuovi("$dir/$voce") : @unlink("$dir/$voce");
        }
        @rmdir($dir);
    }

    private function script(): string
    {
        return (string) file_get_contents(self::SCRIPT);
    }

    /** @return array{0: int, 1: string} codice e output */
    private function esegui(array $argomenti): array
    {
        $cmd = 'bash '.escapeshellarg(self::SCRIPT).' '.implode(' ', array_map('escapeshellarg', $argomenti));
        $processo = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipe, null, ['HOME' => $this->home, 'PATH' => getenv('PATH')]);
        $out = stream_get_contents($pipe[1]);
        fclose($pipe[1]);

        return [proc_close($processo), $out];
    }

    public function test_script_passes_bash_syntax_check(): void
    {
        exec('bash -n '.escapeshellarg(self::SCRIPT).' 2>&1', $out, $code);

        $this->assertSame(0, $code, implode("\n", $out));
    }

    public function test_the_script_no_longer_mentions_a_backup_folder_under_uploads(): void
    {
        $this->assertStringNotContainsString('uploads/sto-backups', $this->script());
        $this->assertStringContainsString('BK="$HOME/sto-backups/$ENV"', $this->script());
    }

    public function test_apply_and_rollback_use_a_backup_folder_outside_public_html(): void
    {
        $this->home = str_replace('\\', '/', sys_get_temp_dir()).'/sto-deploy-'.bin2hex(random_bytes(4));
        $env = 'sterlinaoro.it';
        $wpc = "{$this->home}/www/$env/public_html/wp-content";
        $payload = "{$this->home}/sto-n52-payload/deploy";
        mkdir("$wpc/mu-plugins", 0777, true);
        mkdir("$payload/releases/D9/wp-content/mu-plugins", 0777, true);
        file_put_contents("$wpc/mu-plugins/prova.txt", "vecchio\n");
        file_put_contents("$payload/releases/D9/wp-content/mu-plugins/prova.txt", "nuovo\n");
        file_put_contents("$payload/D9.manifest", 'mu-plugins/prova.txt '.md5("vecchio\n").' '.md5("nuovo\n")."\n");

        [$codice, $out] = $this->esegui([$env, 'D9', 'apply']);

        $this->assertSame(0, $codice, $out);
        $this->assertSame("nuovo\n", file_get_contents("$wpc/mu-plugins/prova.txt"));
        $cartelle = glob("{$this->home}/sto-backups/$env/n52-D9-sterlinaoro-*");
        $this->assertCount(1, $cartelle, $out);
        $this->assertSame("vecchio\n", file_get_contents($cartelle[0].'/files/mu-plugins/prova.txt'));
        $this->assertFileExists($cartelle[0].'/NEW-FILES.txt');
        $this->assertDirectoryDoesNotExist("$wpc/uploads/sto-backups");
        $this->assertStringStartsNotWith("{$this->home}/www/", $cartelle[0]);

        // Il percorso come lo vede lo script (su Windows bash traduce la HOME): lo stampa lui stesso.
        $this->assertSame(1, preg_match('/^backup: (.+)$/m', $out, $m), $out);
        [$codice, $out] = $this->esegui([$env, 'D9', 'rollback', trim($m[1])]);

        $this->assertSame(0, $codice, $out);
        $this->assertSame("vecchio\n", file_get_contents("$wpc/mu-plugins/prova.txt"));

        // Un percorso di backup sotto public_html non e' accettato dal rollback.
        mkdir("$wpc/uploads/sto-backups/n52-D9-x", 0777, true);
        [$codice] = $this->esegui([$env, 'D9', 'rollback', "$wpc/uploads/sto-backups/n52-D9-x"]);
        $this->assertSame(1, $codice);
    }
}
