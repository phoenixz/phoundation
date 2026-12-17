<?php

/**
 * Command devops docker build
 *
 *
 *
 * @author    Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @license   http://opensource.org/licenses/GPL-2.0 GNU Public License, Version 2
 * @copyright Copyright © 2022 Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @package   Phoundation\Scripts
 */


declare(strict_types=1);

use Phoundation\Cli\CliDocumentation;
use Phoundation\Data\Validator\ArgvValidator;
use Phoundation\Developer\Project\Project;
use Phoundation\Virtualization\Docker\DockerFile;


CliDocumentation::setUsage('./pho devops docker build');

CliDocumentation::setHelp('This command can build docker images');


// Validate arguments
$argv = ArgvValidator::new()
                     ->select('-p,--path', true)->isOptional(DIRECTORY_ROOT)->sanitizeFile()
                     ->select('-i,--image', true)->isOptional(Project::getVendorProject() . '-default')->matchesRegex('/^[a-z-]+$/')
                     ->validate();


// Build the docker image
DockerFile::new($argv['image'], $argv['path'])
          ->setRestrictionsObject(DIRECTORY_ROOT, true)
          ->writeConfig()
          ->render();
