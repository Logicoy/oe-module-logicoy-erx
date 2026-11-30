<?php

/**
 * Module version. Bumped on every release.
 *
 * Manage Modules offers Upgrade SQL while a file sql/A-to-B_upgrade.sql has a
 * starting version A that is not below the installed version, and records
 * this version once it has run them. So every release ships one file named
 * <previous>-to-<this version>, with nothing but a comment in it when the
 * schema has not changed: without it Manage Modules would go on showing the
 * previous version. No file may start at or above this version.
 * tests/SqlLayoutTest.php checks both.
 *
 * @package   OpenEMR Module: LogiCoy eRx
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

$v_major = '1';
$v_minor = '0';
$v_patch = '13';
$v_realpatch = '0';
$v_tag = '';
