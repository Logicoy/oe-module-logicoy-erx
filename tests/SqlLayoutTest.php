<?php

/**
 * The module's SQL files, checked against the rules OpenEMR's Manage Modules
 * screen applies to them. Reads files only; no database.
 *
 * The rules are core's, from InstallerController (verified against 7.0.0 and
 * 8.4.1):
 *
 *  - getFilesForUpgrade() reads the module's sql/ directory itself, not a
 *    subfolder, and keeps the files named A_A_A-to-B_B_B_upgrade.sql.
 *  - makeButtonForSqlAction() offers Upgrade SQL while one of those files
 *    starts at a version that is not below the installed one.
 *  - UpgradeModuleSQL() runs those same files in version order, then records
 *    the version from version.php as installed.
 *
 * So a file in the wrong folder is never run, and a file that starts at or
 * above version.php leaves the button showing for ever.
 *
 * @package   OpenEMR Module: LogiCoy eRx
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace LogiCoy\ERx\Tests;

use PHPUnit\Framework\TestCase;

class SqlLayoutTest extends TestCase
{
    /** Core's pattern, as written in InstallerController::getFilesForUpgrade(). */
    private const CORE_UPGRADE_FILE = '/^(\d+)_(\d+)_(\d+)-to-\d+_\d+_\d+_upgrade.sql$/';

    private const PREVIOUS_RELEASE = '1.0.9';

    private function sqlDir(): string
    {
        return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'sql';
    }

    private function moduleVersion(): string
    {
        $v_major = $v_minor = $v_patch = '0';
        include dirname(__DIR__) . DIRECTORY_SEPARATOR . 'version.php';

        return $v_major . '.' . $v_minor . '.' . $v_patch;
    }

    /**
     * The upgrade files core finds in a directory, as starting version =>
     * file name, in version order.
     *
     * @return array<string, string>
     */
    private function filesCoreFinds(string $sqlDir): array
    {
        $found = [];
        foreach (scandir($sqlDir) ?: [] as $name) {
            if (str_starts_with($name, '.')) {
                continue;
            }
            if (preg_match(self::CORE_UPGRADE_FILE, $name, $m)) {
                $found[$m[1] . '.' . $m[2] . '.' . $m[3]] = $name;
            }
        }
        uksort($found, 'version_compare');

        return $found;
    }

    /**
     * The files core runs for an install recorded at the given version; the
     * Upgrade SQL button shows when this is not empty.
     *
     * @return list<string>
     */
    private function filesCoreRuns(string $sqlDir, string $installedVersion): array
    {
        $run = [];
        foreach ($this->filesCoreFinds($sqlDir) as $from => $name) {
            if (version_compare($from, $installedVersion) < 0) {
                continue;
            }
            $run[] = $name;
        }

        return $run;
    }

    private function endVersion(string $fileName): string
    {
        self::assertSame(1, preg_match('/-to-(\d+)_(\d+)_(\d+)_upgrade\.sql$/', $fileName, $m));

        return $m[1] . '.' . $m[2] . '.' . $m[3];
    }

    public function testEveryUpgradeFileIsWhereManageModulesLooks(): void
    {
        self::assertDirectoryDoesNotExist(
            $this->sqlDir() . DIRECTORY_SEPARATOR . 'upgrade',
            'Core reads sql/ only; a file under sql/upgrade/ is never run.'
        );

        $sqlFiles = array_map('basename', glob($this->sqlDir() . DIRECTORY_SEPARATOR . '*.sql') ?: []);
        self::assertContains('install.sql', $sqlFiles);

        $upgradeFiles = array_values(array_diff($sqlFiles, ['install.sql']));
        self::assertNotEmpty($upgradeFiles);
        foreach ($upgradeFiles as $name) {
            self::assertMatchesRegularExpression(self::CORE_UPGRADE_FILE, $name);
        }
        self::assertCount(count($upgradeFiles), $this->filesCoreFinds($this->sqlDir()));
    }

    public function testAnInstallOnThePreviousReleaseIsOfferedTheUpgrade(): void
    {
        $run = $this->filesCoreRuns($this->sqlDir(), self::PREVIOUS_RELEASE);

        self::assertNotEmpty($run, 'No Upgrade SQL button for an install on ' . self::PREVIOUS_RELEASE);

        $sql = '';
        foreach ($run as $name) {
            $sql .= file_get_contents($this->sqlDir() . DIRECTORY_SEPARATOR . $name);
        }
        self::assertStringContainsString('#IfNotTable logicoy_erx_held_draft', $sql);
    }

    public function testTheUpgradeButtonGoesAwayOnceTheUpgradeHasRun(): void
    {
        // Core records version.php's version after the run.
        self::assertSame([], $this->filesCoreRuns($this->sqlDir(), $this->moduleVersion()));
    }

    public function testTheNewestUpgradeFileEndsAtTheModuleVersion(): void
    {
        $ends = array_map($this->endVersion(...), array_values($this->filesCoreFinds($this->sqlDir())));
        usort($ends, 'version_compare');

        self::assertSame($this->moduleVersion(), end($ends));
    }

    /**
     * Core records the module version only after running an upgrade file, so
     * a release without one would leave Manage Modules on the old version.
     */
    public function testAnInstallOnTheReleaseBeforeThisOneIsOfferedItsUpgradeFile(): void
    {
        $files = $this->filesCoreFinds($this->sqlDir());
        $newest = (string) array_key_last($files);

        self::assertSame($this->moduleVersion(), $this->endVersion($files[$newest]));
        self::assertSame([$files[$newest]], $this->filesCoreRuns($this->sqlDir(), $newest));
    }

    public function testFilesInASubfolderAreNotSeen(): void
    {
        // The layout this module shipped up to 1.0.10, rebuilt in a scratch
        // directory: the reason Manage Modules never offered an upgrade.
        $scratch = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'logicoy-sql-layout-' . bin2hex(random_bytes(6));
        $sub = $scratch . DIRECTORY_SEPARATOR . 'upgrade';
        self::assertTrue(mkdir($sub, 0700, true));
        try {
            touch($scratch . DIRECTORY_SEPARATOR . 'install.sql');
            touch($sub . DIRECTORY_SEPARATOR . '1_0_9-to-1_0_10_upgrade.sql');

            self::assertSame([], $this->filesCoreRuns($scratch, self::PREVIOUS_RELEASE));

            rename(
                $sub . DIRECTORY_SEPARATOR . '1_0_9-to-1_0_10_upgrade.sql',
                $scratch . DIRECTORY_SEPARATOR . '1_0_9-to-1_0_10_upgrade.sql'
            );

            self::assertSame(
                ['1_0_9-to-1_0_10_upgrade.sql'],
                $this->filesCoreRuns($scratch, self::PREVIOUS_RELEASE)
            );
        } finally {
            foreach (glob($scratch . DIRECTORY_SEPARATOR . '*.sql') ?: [] as $file) {
                unlink($file);
            }
            foreach (glob($sub . DIRECTORY_SEPARATOR . '*.sql') ?: [] as $file) {
                unlink($file);
            }
            rmdir($sub);
            rmdir($scratch);
        }
    }

    public function testVersionsAreOrderedAsNumbersNotText(): void
    {
        $from = array_keys($this->filesCoreFinds($this->sqlDir()));

        self::assertGreaterThan(
            array_search('1.0.9', $from, true),
            array_search('1.0.10', $from, true),
            '1.0.10 comes after 1.0.9.'
        );
    }

    /**
     * Enable runs install.sql alone, and the upgrade action runs it again to
     * confirm the schema, so it has to hold everything the upgrade files add.
     */
    public function testInstallSqlHoldsEverythingTheUpgradeFilesAdd(): void
    {
        $install = (string) file_get_contents($this->sqlDir() . DIRECTORY_SEPARATOR . 'install.sql');
        $checked = 0;

        foreach ($this->filesCoreFinds($this->sqlDir()) as $name) {
            $sql = (string) file_get_contents($this->sqlDir() . DIRECTORY_SEPARATOR . $name);

            preg_match_all('/^#IfNotTable\s+(\w+)\s*$/m', $sql, $tables);
            foreach ($tables[1] as $table) {
                self::assertMatchesRegularExpression(
                    '/^#IfNotTable\s+' . preg_quote($table, '/') . '\s*$/m',
                    $install,
                    $name . ' creates ' . $table . ', which install.sql does not.'
                );
                $checked++;
            }

            preg_match_all('/^#IfMissingColumn\s+(\w+)\s+(\w+)\s*$/m', $sql, $columns, PREG_SET_ORDER);
            foreach ($columns as [, $table, $column]) {
                self::assertStringContainsString(
                    '`' . $column . '`',
                    $install,
                    $name . ' adds ' . $table . '.' . $column . ', which install.sql does not.'
                );
                $checked++;
            }
        }

        self::assertGreaterThan(0, $checked);
    }

    /**
     * Core runs every file from the installed version on, including ones an
     * install has had before, so a schema statement outside a guard would
     * fail the second time.
     */
    public function testSchemaStatementsInUpgradeFilesAreGuarded(): void
    {
        foreach ($this->filesCoreFinds($this->sqlDir()) as $name) {
            $guarded = false;
            $lines = file($this->sqlDir() . DIRECTORY_SEPARATOR . $name, FILE_IGNORE_NEW_LINES) ?: [];
            foreach ($lines as $number => $line) {
                if (preg_match('/^#If/', $line)) {
                    $guarded = true;
                } elseif (preg_match('/^#EndIf/', $line)) {
                    $guarded = false;
                } elseif (preg_match('/^\s*(CREATE|ALTER|DROP)\s/i', $line)) {
                    self::assertTrue($guarded, $name . ':' . ($number + 1) . ' is outside a guard.');
                }
            }
            self::assertFalse($guarded, $name . ' has a guard that is never closed.');
        }
    }
}
