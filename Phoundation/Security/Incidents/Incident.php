<?php

/**
 * Class Incident
 *
 *
 *
 * @see       DataEntry
 * @author    Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @license   http://opensource.org/licenses/GPL-2.0 GNU Public License, Version 2
 * @copyright Copyright © 2025 Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @package   Phoundation\Security
 * @todo      Incidents should be able to throw exceptions depending on type. AuthenticationFailureExceptions, for
 *            example, should be thrown from here so that it is no longer required for the developer to both register
 *            the incident AND throw the exception
 */


declare(strict_types=1);

namespace Phoundation\Security\Incidents;

use JetBrains\PhpStorm\NoReturn;
use Phoundation\Accounts\Users\Sessions\Session;
use Phoundation\Accounts\Users\User;
use Phoundation\Cli\CliCommand;
use Phoundation\Core\Core;
use Phoundation\Core\Libraries\Library;
use Phoundation\Core\Exception\CoreReadonlyException;
use Phoundation\Core\Log\Log;
use Phoundation\Data\DataEntries\DataEntry;
use Phoundation\Data\DataEntries\DataEntryCore;
use Phoundation\Data\DataEntries\Definitions\Definition;
use Phoundation\Data\DataEntries\Definitions\DefinitionFactory;
use Phoundation\Data\DataEntries\Definitions\Interfaces\DefinitionsInterface;
use Phoundation\Data\DataEntries\Interfaces\IdentifierInterface;
use Phoundation\Data\DataEntries\Traits\TraitDataEntryBody;
use Phoundation\Data\DataEntries\Traits\TraitDataEntryCreatedBy;
use Phoundation\Data\DataEntries\Traits\TraitDataEntryData;
use Phoundation\Data\DataEntries\Traits\TraitDataEntryDetails;
use Phoundation\Data\DataEntries\Traits\TraitDataEntryException;
use Phoundation\Data\DataEntries\Traits\TraitDataEntryTitle;
use Phoundation\Data\DataEntries\Traits\TraitDataEntryType;
use Phoundation\Data\DataEntries\Traits\TraitDataEntryUrl;
use Phoundation\Data\Enums\EnumPoadTypes;
use Phoundation\Data\Interfaces\IteratorInterface;
use Phoundation\Data\Iterator;
use Phoundation\Data\Poad\Poad;
use Phoundation\Data\Validator\Interfaces\ValidatorInterface;
use Phoundation\Exception\OutOfBoundsException;
use Phoundation\Exception\PhoException;
use Phoundation\Notifications\Notification;
use Phoundation\Security\Incidents\Exception\IncidentsException;
use Phoundation\Security\Incidents\Interfaces\IncidentInterface;
use Phoundation\Utils\Arrays;
use Phoundation\Utils\Exception\JsonException;
use Phoundation\Utils\Json;
use Phoundation\Utils\Strings;
use Phoundation\Web\Html\Enums\EnumDisplayMode;
use Phoundation\Web\Html\Enums\EnumElement;
use Phoundation\Web\Html\Enums\EnumInputType;
use Phoundation\Web\Http\Url;
use Phoundation\Web\Routing\Route;
use Throwable;


class Incident extends DataEntryCore implements IncidentInterface
{
    use TraitDataEntryBody;
    use TraitDataEntryData;
    use TraitDataEntryDetails;
    use TraitDataEntryException {
        setException as protected __setException;
    }
    use TraitDataEntryCreatedBy;
    use TraitDataEntryTitle;
    use TraitDataEntryType;
    use TraitDataEntryUrl;


    /**
     * Tracks the log level threshold for this incident
     *
     * @var int|bool
     */
    protected int|bool $log = true;


    /**
     * Sets if this incident causes a notification to the specified groups
     *
     * @var IteratorInterface $notify_roles
     */
    protected IteratorInterface $notify_roles;


    /**
     * Incident class constructor
     *
     * @param IdentifierInterface|array|string|int|false|null $identifier
     */
    public function __construct(Throwable|IdentifierInterface|array|string|int|false|null $identifier = false)
    {
        if (!isset($this->meta_columns)) {
            // By default, the Notification object has created_by NOT meta so that it can set it manually
            $this->meta_columns = [
                'id',
                'created_on',
                'modified_on',
                'modified_by',
                'meta_id',
                'status',
                'meta_state',
            ];
        }

        $this->setSeverity(EnumSeverity::severe);

        if ($this->isNew()) {
            // By default, the object is created by the current user
            $this->setCreatedBy(Session::getUsersId());
        }

        if ($identifier instanceof Throwable) {
            parent::__construct();
            $this->setException($identifier);

        } else {
            parent::__construct($identifier);
        }
    }


    /**
     * Returns a new DataEntry object
     *
     * @param IdentifierInterface|array|string|int|false|null $identifier
     *
     * @return static
     */
    public static function new(Throwable|IdentifierInterface|array|string|int|false|null $identifier = false): static
    {
        return new static($identifier);
    }


    /**
     * Returns the table name used by this object
     *
     * @return string|null
     */
    public static function getTable(): ?string
    {
        return 'security_incidents';
    }


    /**
     * Returns the name of this DataEntry class
     *
     * @return string
     */
    public static function getEntryName(): string
    {
        return 'security incident';
    }


    /**
     * Returns the field that is unique for this object
     *
     * @return string|null
     */
    public static function getUniqueColumn(): ?string
    {
        return null;
    }


    /**
     * Returns if this incident is logged in the text log
     *
     * @return int|bool
     */
    public function getLog(): int|bool
    {
        return $this->log;
    }


    /**
     * Sets if this incident is logged in the text log
     *
     * @param int|bool $level
     *
     * @return static
     */
    public function setLog(int|bool $level): static
    {
        $this->log = $level;
        return $this;
    }


    /**
     * Sets the exception for this incident
     *
     * @param Throwable|array|string|null $exception
     * @param int                         $log
     * @param array|string                $notify_roles
     *
     * @return static
     */
    public function setException(Throwable|array|string|null $exception, int $log = 10, array|string $notify_roles = 'developer'): static
    {
        if ($exception) {
            if (is_string($exception) or is_array($exception)) {
                // This is (presumably) a JSON encoded exception data source. Import it into a new exception
                $exception = PhoException::newFromSource($exception);
            }

            if ($exception instanceof PhoException) {
                $this->setTitle(tr('Encountered exception'))
                     ->setType('exception')
                     ->setUrl(PLATFORM_WEB ? Route::getRequest() : CliCommand::getRequest())
                     ->setSeverity($exception->isWarning() ? EnumSeverity::medium : EnumSeverity::high)
                     ->setBody(get_null(implode(PHP_EOL, $exception->getMessages())) ?? $exception->getMessage())
                     ->setDetails([
                         'exception' => $exception->getSource(),
                         'data'      => $exception->getData(),
                         'details'   => Core::getProcessDetails(),
                         'backtrace' => $exception->getTrace(),
                     ]);

            } else {
                $this->setTitle(tr('Encountered exception'))
                     ->setType('exception')
                     ->setUrl(PLATFORM_WEB ? Route::getRequest() : CliCommand::getRequest())
                     ->setSeverity(EnumSeverity::severe)
                     ->setBody($exception->getMessage())
                     ->setDetails([
                         'exception' => Poad::generateString(['message' => $exception->getMessage(), 'backtrace' => $exception->getTrace()], PhoException::class, EnumPoadTypes::object, null, true),
                         'details'   => Core::getProcessDetails(),
                     ]);
            }
        }

        // Set this for all exceptions
        return $this->__setException($exception)
                    ->setNotifyRoles($notify_roles)
                    ->setLog($log);
    }


    /**
     * Returns the roles iterator containing who will be notified about this incident
     *
     * @return IteratorInterface
     */
    public function getNotifyRoles(): IteratorInterface
    {
        if (empty($this->notify_roles)) {
            $this->notify_roles = new Iterator();
        }

        return $this->notify_roles;
    }


    /**
     * Sets the roles iterator containing who will be notified about this incident
     *
     * @param IteratorInterface|array|string|null $notify_roles
     *
     * @return static
     */
    public function setNotifyRoles(IteratorInterface|array|string|null $notify_roles): static
    {
        if ($notify_roles) {
            $this->notify_roles = Iterator::force($notify_roles);
            return $this;
        }

        unset($this->notify_roles);
        return $this;
    }


    /**
     * Sets the severity for this object
     *
     * @param EnumSeverity|string|null $severity
     *
     * @return static
     */
    public function setSeverity(EnumSeverity|string|null $severity): static
    {
        if (is_string($severity)) {
            $severity = EnumSeverity::from($severity);
        }

        return $this->set($severity?->value, 'severity');
    }


    /**
     * Saves the incident to the database
     *
     * @param bool        $force
     * @param bool        $skip_validation
     * @param string|null $comments
     *
     * @return static
     */
    public function save(bool $force = false, bool $skip_validation = false, ?string $comments = null): static
    {
        $severity = strtolower($this->getSeverity());

        if (!Library::get('system', 'security')->supportsDataEntries()) {
            // Init is running and the database version is too low for the Incident DataEntry (not all currently required columns are available yet). Writing
            // would fail and hide the original problem, so log the incident instead
            Log::warning(ts('Not saving Incident to database, init is running and library "system/security" has not yet reached init version ":version" which the Incident DataEntry requires. Logging incident ":title" instead: :body', [
                ':version' => Library::get('system', 'security')->getDataEntryAvailableFromVersion(),
                ':title'   => $this->getTitle(),
                ':body'    => $this->getBody(),
            ]));

            $this->log($severity === 'notice' ? 'notice' : 'severe', $this->getDetails());
            return $this;
        }

        // Save the incident
        try {
            parent::save($force, $skip_validation, $comments);

        } catch (CoreReadonlyException) {
            // Cannot save incidents when Core is in readonly mode!
            Log::warning(ts('Cannot save Incident object for Session ":session" for user ":user" from IP ":ip", core is readonly', [
                ':session'  => Session::getId(),
                ':user'     => Session::getUsersLogId(),
                ':ip'       => Session::getIpAddress(),
            ]));

            // Force logging and make it always severe to be sure it gets attention
            $this->log = 9;
            $severity  = 'severe';
        }

        $details = $this->getDetails();

        // Default details added to security incidents medium or higher
        if ($this->severityIsEqualOrHigherThan(EnumSeverity::medium)) {
            $this->addDetails([
                'process' => Core::getProcessDetails(),
            ]);
        }

        // Notify anybody? If we notify somebody, logging is not required as the notification will log too
        if (isset($this->notify_roles)) {
            if (static::canNotify()) {
                $this->notify($severity, $details);

            } else {
                // Notifications are not available (see Incident::canNotify()), log instead
                Log::warning(ts('Not sending notification for Incident, notifications are currently not available. Logging incident instead'));

                $this->log = 9;
            }
        }

        // So no notifications, should we log this?
        if ($this->log) {
            $this->log($severity, $details);
        }

        return $this;
    }


    /**
     * Returns true if notifications can be sent
     *
     * Notifications require the "system/notifications" library to support its DataEntry objects, which during init is
     * only the case once it reached the required init version. Later, other requirements (like available configuration)
     * may be added here
     *
     * @return bool
     */
    public static function canNotify(): bool
    {
        return Library::get('system', 'notifications')->supportsDataEntries();
    }


    /**
     * Writes this incident to the log
     *
     * @param string $severity
     * @param mixed  $details
     *
     * @return static
     */
    protected function log(string $severity, mixed $details): static
    {
        switch ($severity) {
            case 'notice':
                // no break

            case 'low':
                Log::notice(ts('Security notice (:id): :message', [
                    ':id'      => $this->getId(false) ?? '-',
                    ':message' => $this->getTitle(),
                ]), (is_integer($this->log) ? $this->log : 3));

                break;

            case 'severe':
                // no break

            case 'high':
                // no break

            case 'medium':
                Log::warning(ts('Registered incident ":id [:severity]" with title ":title" because: :body', [
                    ':id'       => $this->getId(false) ?? '-',
                    ':severity' => $severity,
                    ':title'    => $this->getTitle(),
                    ':body'     => $this->getBody(),
                ]), (is_integer($this->log) ? $this->log : 7), echo_screen: false);

                if ($details) {
                    Log::warning(print_r($details, true), (is_integer($this->log) ? $this->log : 7), clean: false, echo_screen: false);
                }

                break;

            default:
                Log::error(ts('Registered incident ":id [:severity]" with title ":title" because: :body', [
                    ':id'       => $this->getId(false) ?? '-',
                    ':severity' => $severity,
                    ':title'    => $this->getTitle(),
                    ':body'     => $this->getBody(),
                ]), (is_integer($this->log) ? $this->log : 9), echo_screen: false);

                if ($details) {
                    Log::error(print_r($details, true), (is_integer($this->log) ? $this->log : 9), clean: false, echo_screen: false);
                }
        }

        return $this;
    }


    /**
     * Sends notifications about this incident
     *
     * @param string     $severity
     * @param array|null $details
     *
     * @return static
     */
    protected function notify(string $severity, ?array $details): static
    {
        // Notify the specified roles
        $notification = Notification::new();

        switch ($severity) {
            case 'notice':
                $notification->setMode(EnumDisplayMode::information);
                break;

            case 'low':
                $notification->setMode(EnumDisplayMode::notice);
                break;

            case 'medium':
                $notification->setMode(EnumDisplayMode::warning);
                break;

            default:
                $notification->setMode(EnumDisplayMode::danger);
                break;
        }

        // Some incidents may have Type and Title specified, but not Body. Fix that for the notification
        $body = get_null($this->getBody());

        $notification->setUrl(Url::new('security/incident+' . $this->getId() . '.html')->makeWww())
                     ->setRoles($this->notify_roles)
                     ->setTitle($body ? $this->getTitle(): $this->getType())
                     ->setMessage($body ?? $this->getTitle())
                     ->setDetails($details)
                     ->send(false);

        return $this;
    }


    /**
     * Returns the severity for this object
     *
     * @return string
     */
    public function getSeverity(): string
    {
        return $this->getTypesafe('string', 'severity', EnumSeverity::unknown->value);
    }


    /**
     * Returns true if the current severity is higher than the specified severity
     *
     * @param EnumSeverity $severity
     *
     * @return bool
     */
    public function severityIsEqualOrHigherThan(EnumSeverity $severity): bool
    {
        switch ($severity) {
            case EnumSeverity::severe:
                if ($this->getSeverity() === EnumSeverity::severe->value) {
                    return true;
                }

                return false;

            case EnumSeverity::high:
                return match ($this->getSeverity()) {
                    EnumSeverity::severe->value,
                    EnumSeverity::high->value => true,
                    default => false,
                };

            case EnumSeverity::medium:
                return match ($this->getSeverity()) {
                    EnumSeverity::low->value,
                    EnumSeverity::notice->value => false,
                    default => true,
                };

            case EnumSeverity::low:
                if ($this->getSeverity() === EnumSeverity::notice->value) {
                    return false;
                }

                return true;

            case EnumSeverity::notice:
                if ($this->getSeverity() === EnumSeverity::notice->value) {
                    return true;
                }

                return false;


            case EnumSeverity::unknown:
                // Do not know, assume its severe?
                return true;
        }

        throw new OutOfBoundsException(tr('Unknown severity ":severity" specified', [
            ':severity' => $severity,
        ]));
    }


    /**
     * Throws an exception from this incident
     *
     * @param string|null $exception
     * @param bool        $non_production_environment_only
     *
     * @return static
     */
    public function throw(?string $exception = null, bool $non_production_environment_only = false): static
    {
        if ($non_production_environment_only and Core::isProductionEnvironment()) {
            // We are on a production environment and can continue after registering the incident
            return $this;
        }

        if (empty($exception)) {
            if (empty($this->getException())) {
                $exception = IncidentsException::class;

            } else {
                $exception = $this->getException()::class;
            }

        } elseif(!is_a($exception, Throwable::class, true)) {
            // Specified class is NOT a Throwable exception class. Register incident and continue
            Incident::new()
                    ->setSeverity(EnumSeverity::severe)
                    ->setTitle(tr('Invalid exception class ":class" specified', [
                        ':class' => $exception,
                    ]))
                    ->setBody(tr('The specified exception class ":class" is not a throwable exception that extends the PHP ":throwable" class', [
                        ':class'     => $exception,
                        ':throwable' => Throwable::class,
                    ]))
                    ->save()
                    ->throw(OutOfBoundsException::class);
        }

        throw $exception::new($this->getTitle())
                        ->addMessages($this->getBody())
                        ->addData([
                            'data'    => $this->getData(),
                            'details' => $this->getDetails()
                        ]);
    }


    /**
     * Sets the available data keys for this entry
     *
     * @param DefinitionsInterface $_definitions
     *
     * @return Incident
     */
    protected function setDefinitionsObject(DefinitionsInterface $_definitions): static
    {
        $_definitions->removeKeys('meta_divider')

                     ->add(DefinitionFactory::newCreatedBy()
                                             ->setOptional(true))

                     ->add(DefinitionFactory::newDivider('meta_divider'))

                     ->add(Definition::new('type')
                                     ->setLabel(tr('Incident type'))
                                     ->setDisabled(true)
                                     ->setDefault(tr('Unknown'))
                                     ->setSize(6)
                                     ->setMaxLength(64))

                     ->add(Definition::new('severity')
                                     ->setElement(EnumElement::select)
                                     ->setLabel(tr('Severity'))
                                     ->setDisabled(true)
                                     ->setReadonly(true)
                                     ->setSize(6)
                                     ->setMaxLength(6)
                                     ->setSource([
                                         EnumSeverity::notice->value  => tr('Notice'),
                                         EnumSeverity::low->value     => tr('Low'),
                                         EnumSeverity::medium->value  => tr('Medium'),
                                         EnumSeverity::high->value    => tr('High'),
                                         EnumSeverity::severe->value  => tr('Severe'),
                                         EnumSeverity::unknown->value => tr('Unknown'),
                                     ]))

                     ->add(Definition::new('title')
                                     ->setLabel(tr('Title'))
                                     ->setDisabled(true)
                                     ->setSize(12)
                                     ->setMinLength(4)
                                     ->setMaxLength(255))

                     ->add(DefinitionFactory::newDescription('body')
                                            ->setLabel(tr('Body'))
                                            ->setDisabled(true))

                     ->add(Definition::new('details')
                                     ->setElement(EnumElement::textarea)
                                     ->setLabel(tr('Details'))
                                     ->setOptional(true)
                                     ->setDisabled(true)
                                     ->setSize(12)
                                     ->setRows(15)
                                     ->setMaxLength(16_777_200)
                                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                                         $_validator->sanitizeEncodeJson();
                                     })
                                     ->setDisplayCallback(function (mixed $details, array $source) {
                                         // Since the details almost always have an array encoded in JSON, decode it and
                                         // display it using print_r
                                         if (!$details) {
                                             return null;
                                         }

                                         try {
                                             if (is_string($details)) {
                                                 // Details are JSON encoded, decode here
                                                 $details = Json::decode($details);
                                             }

                                             $return  = '';
                                             $lines   = [];
                                             $largest = Arrays::getLongestKeyLength($details);

                                             // Reformat the details into a human-readable table string
                                             foreach ($details as $key => $value) {
                                                 if (!is_data_scalar($value)) {
                                                     $value = Strings::log($value);
                                                 }

                                                 $lines[] .= Strings::size($key, $largest) . ' : ' . $value;
                                             }

                                             return $return . implode(PHP_EOL, $lines);

                                         } catch (JsonException $e) {
                                             // We could not decode it! Why? Let's move on, it is not THAT important... yet
                                             Log::warning($e);

                                             return isset_get($value);
                                         }
                                     }))

                     ->add(Definition::new('url')
                                     ->setOptional(true)
                                     ->setDisabled(true)
                                     ->setLabel('URL')
                                     ->setSize(12)
                                     ->setMaxLength(2048))

                     ->add(DefinitionFactory::newData('exception')
                                            ->setDisabled(true)
                                            ->setLabel('Exception')
                                            ->setRows(15)
                                            ->setNoValidation(true))

                     // This column requires no validation because the content is too complex and unpredictable to
                     // validate, and the source is trusted because it comes from ourselves
                     ->add(Definition::new('data')
                                     ->setOptional(true)
                                     ->setDisabled(true)
                                     ->setInputType(EnumInputType::array_json)
                                     ->setLabel('Data')
                                     ->setSize(12)
                                     ->setRows(15)
                                     ->setMaxLength(16_777_200)
                                     ->setNoValidation(true));

        return $this;
    }
}
