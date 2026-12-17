<?php

/**
 * Command devops kubernetes deployments create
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
use Phoundation\Core\Log\Log;
use Phoundation\Data\Validator\ArgvValidator;
use Phoundation\Developer\Project\Project;
use Phoundation\Virtualization\Kubernetes\Deployments\Deployment;


CliDocumentation::setUsage('./pho devops kubernetes save deployment');

CliDocumentation::setHelp('This command saves a Kubernetes deployment file');


// Validate arguments
$argv = ArgvValidator::new()
    ->select('-n,--name', true)->isOptional(Project::getVendorProject() . '-web')->matchesRegex('/^[a-z0-9-]+$/')
    ->select('-i,--image', true)->isOptional('localhost:5000/' . Project::getVendorProject() . '-default')->matchesRegex('/^[a-z0-9-]+$/')
    ->select('-r,--replicas', true)->isOptional(1)->isBetween(1, 1000000)
    ->validate();


// Create new deployment and apply it
$deployment = Deployment::new()
    ->setName($argv['name'])
    ->setImage($argv['image'])
    ->setReplicas($argv['replicas'])
    ->save();

Log::success(ts('Saved deployment file ":file"', [':file' => $deployment->getObjectFile()->getFileObject()]), 10);
