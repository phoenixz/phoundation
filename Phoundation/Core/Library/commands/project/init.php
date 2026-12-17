<?php

/**
 * Command project init
 *
 * This is the init script for the project. Run this script to ensure that the database is running with the same version
 * as the code
 *
 * @author    Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @license   http://opensource.org/licenses/GPL-2.0 GNU Public License, Version 2
 * @copyright Copyright © 2022 Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @package   Phoundation\Core
 */


declare(strict_types=1);

use Phoundation\Cli\CliDocumentation;
use Phoundation\Core\Core;
use Phoundation\Core\Libraries\Libraries;
use Phoundation\Core\Libraries\Library;
use Phoundation\Data\Validator\ArgvValidator;
use Phoundation\Developer\Project\Project;
use Phoundation\Utils\Strings;


CliDocumentation::setAutoComplete([
    'arguments' => [
        '--drop'           => false,
        '--import'         => false,
        '--min'            => true,
        '--max'            => true,
        '-c,--comments'    => true,
        '-d,--demo'        => false,
        '-l,--libraries'   => true,
        '-p,--plugins'     => false,
        '-s,--system'      => false,
        '-t,--templates'   => false,
        '-v,--set-version' => true,
    ]
]);

CliDocumentation::setUsage('./pho project init [OPTIONS]
./pho project init --drop
./pho project init --import
./pho project init --set-version "system/core/0.0.5,medinet/network/0.8.0"');

CliDocumentation::setHelp('This command allows you to setup a new project


ARGUMENTS


[--drop]                                Drops the project database and start init from version 0.0.0

[--force]                               (SYSTEM FLAG) If set, will run import (That is, truncate old data and import
                                        new) even if data was already available

[--import]                              Run import for all libraries that support it. This will automatically import all
                                        data for all systems. Since this requires (amongst things) downloading and
                                        importing (sometimes) very large data sets, this may take a little while

[-l / --libraries LIBRARIES]            Comma delimited field. Only available if --import was specified. If specified,
                                        will only execute import for libraries matching the names specified

[--min NUMBER (10)]                     If demo mode is enabled, this will specified the minimum number of records added
                                        in each library

[--max NUMBER (1000)]                   If demo mode is enabled, this will specified the maximum number of records added
                                        in each library

[-d / --demo]                           If specified, will load demo data into the database tables so the project can
                                        quickly show actual functionality

[-p, --no-plugins]                      Do NOT initalize plugin libraries

[-s, --no-system]                       Do NOT initialize project libraries

[-t, --no-templates]                    Do NOT initialize template libraries

[-c, --comments COMMENTS]               The optional comments to add in the versions table about this init

[-v, --set-version VENDOR/NAME/VERSION  Will update the specified libraries to the specified version before
     [,VENDOR/NAME/VERSION, ...]]       initialization is executed. This is useful to re-run a specific version update');


// Get command line arguments
$argv = ArgvValidator::new()
                     ->select('--drop')->isOptional(false)->isBoolean()
                     ->select('--import')->isOptional(false)->isBoolean()
                     ->select('--min', true)->isOptional(10)->isNatural()
                     ->select('--max', true)->isOptional(1000)->isNatural()
                     ->select('-c,--comments', true)->isOptional()->isPrintable()
                     ->select('-d,--demo')->isOptional()->isBoolean()
                     ->select('-l,--libraries', true)->isOptional()->isString()->sanitizeForceArray()
                     ->select('-p,--plugins')->isOptional(false)->isBoolean()
                     ->select('-s,--system')->isOptional(false)->isBoolean()
                     ->select('-t,--templates')->isOptional(false)->isBoolean()
                     ->select('-v,--set-version', true)->isOptional()->hasMaxCharacters(2048)->sanitizeForceArray()->forEachField()->matchesRegex('/^[a-z0-9-_]+\/[a-z0-9-_]+\/v?\d{1,4}\.\d{1,4}\.\d{1,4}$/i')
                     ->validate();


// Drop the database and start from scratch? DANGER!
if ($argv['drop']) {
    Libraries::reset();
}


// Update the version for specified libraries
if ($argv['set_version']) {
    foreach ($argv['set_version'] as $lib_version) {
        $lib_version = strtolower($lib_version);
        $vendor      = Strings::until($lib_version, '/');
        $library     = Strings::from($lib_version, '/');
        $version     = Strings::from($library, '/');
        $version     = Strings::from($version, 'v');
        $library     = Strings::until($library, '/');

        Library::get($vendor, $library)->setVersion($version);
    }
}


// Initialize the system
Core::setTimeout(config()->getInteger('system.timeouts.project-init', 600));
Libraries::initialize(!$argv['system'], !$argv['plugins'], !$argv['templates'], $argv['comments'], $argv['libraries']);


// Run import?
if ($argv['import']) {
    Project::import($argv['demo'], $argv['min'], $argv['max'], $argv['libraries']);
}


//    // During init, force EMULATE_PREPARES because loads of init stuff will NOT work without
//    foreach ($_CONFIG['db'] as $name => &$connector) {
//        if ($name == 'default') continue;
//
//        if (!empty($connector['init'])) {
//            $connector['attributes'] = array(PDO::ATTR_EMULATE_PREPARES => true,
//                PDO::ATTR_STRINGIFY_FETCHES => true);
//        }
//    }
