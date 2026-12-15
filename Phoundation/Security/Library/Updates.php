<?php

/**
 * Updates class
 *
 * This is the Init class for the Security library
 *
 * @see       \Phoundation\Core\Libraries\Updates
 * @author    Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @license   http://opensource.org/licenses/GPL-2.0 GNU Public License, Version 2
 * @copyright Copyright © 2025 Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @package   Phoundation\Core
 */


declare(strict_types=1);

namespace Phoundation\Security\Library;


class Updates extends \Phoundation\Core\Libraries\Updates
{
    /**
     * The current version for this library
     *
     * @return string
     */
    public function version(): string
    {
        return '0.8.0';
    }


    /**
     * Returns the init version from which the database structure of this library meets the requirements of its
     * DataEntry objects
     *
     * Init version 0.8.0 added the modified_on and modified_by columns to security_incidents, required to register
     * incidents during init
     *
     * @return string
     */
    public function getDataEntryAvailableFromVersion(): string
    {
        return '0.8.0';
    }


    /**
     * The list of version updates available for this library
     *
     * @return void
     */
    public function updates(): void
    {
        $this->addUpdate('0.0.5', function () {
            // Add security incidents table
            sql()->getSchemaObject()->getTableObject('security_incidents')->getDefineObject()
                 ->setColumns('
                    `id` bigint NOT NULL AUTO_INCREMENT,
                    `created_on` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `created_by` bigint DEFAULT NULL,
                    `meta_id` bigint NULL DEFAULT NULL,
                    `meta_state` varchar(16) CHARACTER SET latin1 DEFAULT NULL,
                    `status` varchar(16) CHARACTER SET latin1 DEFAULT NULL,
                    `type` varchar(64) NOT NULL,
                    `severity` ENUM("notice", "low", "medium", "high", "severe") NOT NULL,
                    `title` varchar(255) NOT NULL,
                    `details` text NULL,
                ')->setIndices('                
                    PRIMARY KEY (`id`),
                    KEY `created_by` (`created_by`),
                    KEY `created_on` (`created_on`),
                    KEY `meta_id` (`meta_id`),
                    KEY `status` (`status`),
                    KEY `type` (`type`),
                    KEY `severity` (`severity`)
                ')->setForeignKeys('
                    CONSTRAINT `fk_security_incidents_created_by` FOREIGN KEY (`created_by`) REFERENCES `accounts_users` (`id`) ON DELETE RESTRICT,
                ')->create();

        })->addUpdate('0.0.6', function () {
            sql()->getSchemaObject()->getTableObject('security_puks_keys')->drop();

            // Add PUKS keys table
            sql()->getSchemaObject()->getTableObject('security_puks_keys')->getDefineObject()
                 ->setColumns('
                    `id` bigint NOT NULL AUTO_INCREMENT,
                    `created_on` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `created_by` bigint DEFAULT NULL,
                    `meta_id` bigint NULL DEFAULT NULL,
                    `meta_state` varchar(16) CHARACTER SET latin1 DEFAULT NULL,
                    `status` varchar(16) CHARACTER SET latin1 DEFAULT NULL,
                    `key` text NOT NULL,
                    `comments` text DEFAULT NULL
                ')->setIndices('
                    PRIMARY KEY (`id`),
                    KEY `created_on` (`created_on`),
                    KEY `created_by` (`created_by`),
                    KEY `status` (`status`),
                    KEY `meta_id` (`meta_id`),
                ')->setForeignKeys('
                    CONSTRAINT `fk_security_puks_keys_meta_id` FOREIGN KEY (`meta_id`) REFERENCES `meta` (`id`) ON DELETE CASCADE,
                    CONSTRAINT `fk_security_puks_keys_created_by` FOREIGN KEY (`created_by`) REFERENCES `accounts_users` (`id`) ON DELETE RESTRICT,
                ')->create();

        })->addUpdate('0.0.15', function () {
            sql()->getSchemaObject()
                 ->getTableObject('security_incidents')->getAlterObject()
                 ->changeColumn('`severity`', '`severity` ENUM("notice", "low", "medium", "high", "severe") NULL');

        })->addUpdate('0.0.20', function () {
            sql()->getSchemaObject()
                 ->getTableObject('security_incidents')->getAlterObject()
                 ->addColumn('`body` text NOT NULL', 'AFTER `title`');

        })->addUpdate('0.1.0', function () {
            $table = sql()->getSchemaObject()->getTableObject('security_incidents');

            if (!$table->columnExists('url')) {
                $table->getAlterObject()->addColumn('`url` varchar(2048) COLLATE utf8mb4_general_ci NULL DEFAULT NULL,', 'AFTER `details`');
            }

            if (!$table->columnExists('exception')) {
                $table->getAlterObject()->addColumn('`exception` mediumtext COLLATE utf8mb4_general_ci NULL DEFAULT NULL,', 'AFTER `url`');
            }

            if (!$table->columnExists('data')) {
                $table->getAlterObject()->addColumn('`data` mediumtext COLLATE utf8mb4_general_ci NULL DEFAULT NULL,', 'AFTER `exception`');
            }

        })->addUpdate('0.1.1', function () {
            sql()->getSchemaObject()->getTableObject('security_incidents')->getAlterObject()
                 ->modifyColumn('`body`'   , 'text COLLATE utf8mb4_general_ci NULL DEFAULT NULL,')
                 ->modifyColumn('`details`', 'text COLLATE utf8mb4_general_ci NULL DEFAULT NULL,');

        })->addUpdate('0.1.2', function () {
            sql()->getSchemaObject()->getTableObject('security_incidents')->getAlterObject()
                 ->modifyColumn('`details`'   , 'mediumtext COLLATE utf8mb4_general_ci NULL DEFAULT NULL,');

        })->addUpdate('0.8.0', function () {
            // Add support for modified_on and modified_by
            $this->ensureModifiedColumns([
                'security_incidents',
                'security_puks_keys',
            ]);
        });
    }
}
