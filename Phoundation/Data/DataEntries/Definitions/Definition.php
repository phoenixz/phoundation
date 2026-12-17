<?php

/**
 * Class Definition
 *
 * Contains the definitions for a single DataEntry object column
 *
 * @author    Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @license   http://opensource.org/licenses/GPL-2.0 GNU Public License, Version 2
 * @copyright Copyright © 2025 Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @package   Phoundation\Data
 *
 * @todo Split this into different Definition classes for different input types. Each input type (textarea, input text, input select, you name it) should have its own Definitions class and input controls should be generated from the Definition class type. Each Definition class should ONLY have methods relevant to their input control
 * @todo Input control attributes must be updated so that their internal source also is managed with source arrays. This way, setDefinition() could literally dump the definition source array into an input control source array
 */


declare(strict_types=1);

namespace Phoundation\Data\DataEntries\Definitions;

use DateTimeZone;
use PDOStatement;
use Phoundation\Core\Log\Log;
use Phoundation\Data\DataEntries\Definitions\Exception\DefinitionException;
use Phoundation\Data\DataEntries\Definitions\Interfaces\DefinitionInterface;
use Phoundation\Data\DataEntries\Interfaces\DataEntryInterface;
use Phoundation\Data\Interfaces\IteratorInterface;
use Phoundation\Data\Traits\TraitDataDataEntry;
use Phoundation\Filesystem\Traits\TraitDataRestrictions;
use Phoundation\Data\Validator\Exception\ValidationFailedException;
use Phoundation\Data\Validator\Interfaces\ArgvValidatorInterface;
use Phoundation\Data\Validator\Interfaces\ValidatorInterface;
use Phoundation\Databases\Connectors\Interfaces\ConnectorInterface;
use Phoundation\Databases\Sql\Interfaces\QueryBuilderInterface;
use Phoundation\Databases\Sql\Interfaces\SqlQueryInterface;
use Phoundation\Date\Interfaces\PhoDateTimeInterface;
use Phoundation\Exception\NotExistsException;
use Phoundation\Exception\OutOfBoundsException;
use Phoundation\Exception\UnderConstructionException;
use Phoundation\Filesystem\Interfaces\PhoDirectoryInterface;
use Phoundation\Security\Incidents\EnumSeverity;
use Phoundation\Security\Incidents\Incident;
use Phoundation\Utils\Arrays;
use Phoundation\Utils\Strings;
use Phoundation\Web\Html\Components\Interfaces\RenderInterface;
use Phoundation\Web\Html\Components\Interfaces\ScriptInterface;
use Phoundation\Web\Html\Components\Interfaces\ScriptsInterface;
use Phoundation\Web\Html\Components\Scripts;
use Phoundation\Web\Html\Enums\EnumElement;
use Phoundation\Web\Html\Enums\EnumInputType;
use Phoundation\Web\Html\Html;
use Phoundation\Web\Html\Traits\TraitBeforeAfterContent;
use ReturnTypeWillChange;
use Stringable;
use Throwable;
use ValueError;

class Definition implements DefinitionInterface
{
    use TraitBeforeAfterContent;
    use TraitDataRestrictions;
    use TraitDataDataEntry {
        setDataEntryObject as protected __setDataEntry;
    }


//    /**
//     * Supported input element types
//     *
//     * @var array[] $supported_input_types
//     */
//    protected static array $supported_input_types = [
//        'button',
//        'checkbox',
//        'color',
//        'date',
//        'datetime-local',
//        'email',
//        'file',
//        'hidden',
//        'image',
//        'month',
//        'number',
//        'password',
//        'radio',
//        'range',
//        'reset',
//        'search',
//        'select',
//        'submit',
//        'tel',
//        'text',
//        'time',
//        'url',
//        'week',
//        'auto-suggest',
//        'array_json',
//    ];

    /**
     * Tracks requested modifications to the query builder for the linked data_entry
     *
     * @var array $query_builder_modifications
     */
    protected array $query_builder_modifications;

    /**
     * Validations to execute to ensure
     */
    protected array $_validations = [];

    /**
     * Definitions for this Definition
     *
     * FIELD          DATATYPE           DEFAULT VALUE  DESCRIPTION
     * value          mixed              null           The value for this entry
     * visible        boolean            true           If false, this key will not be shown on web, and be readonly
     * virtual        boolean            false          If true, this key will be visible and can be modified but it
     *                                                  will not exist in database. It instead will be used to generate
     *                                                  a different column
     * element        string|null        "input"        Type of element, input, select, or text or callable function
     * type           string|null        "text"         Type of input element, if element is "input"
     * readonly       boolean            false          If true, will make the input element readonly
     * disabled       boolean            false          If true, the column will be displayed as disabled
     * label          string|null        null           If specified, will show a description label in HTML
     * size           int [1-12]         12             The HTML boilerplate column size, 1 - 12 (12 being the whole
     *                                                  row)
     * source         array|string|null  null           Array or query source to get contents for select, or single
     *                                                  value for text inputs
     * execute        array|null         null           Bound execution variables if specified "source" is a query
     *                                                  string
     * complete       array|bool|null    null           If defined must be bool or contain array with key "noword"
     *                                                  and "word". each key must contain a callable function that
     *                                                  returns an array with possible words for shell auto
     *                                                  completion. If bool, the system will generate this array
     *                                                  automatically from the rows for this column
     * cli            string|null        null           If set, defines the alternative column name definitions for
     *                                                  use with CLI. For example, the column may be name, whilst
     *                                                  the cli column name may be "-n,--name"
     * optional       boolean            false          If true, the column is optional and may be left empty
     * title          string|null        null           The title attribute which may be used for tooltips
     * placeholder    string|null        null           The placeholder attribute which typically shows an example
     * maxlength      string|null        null           The maxlength attribute which typically shows an example
     * pattern        string|null        null           The pattern the value content should match in browser client
     * min            string|null        null           The minimum amount for numeric inputs
     * max            string|null        null           The maximum amount for numeric inputs
     * step           string|null        null           The up / down step for numeric inputs
     * default        mixed              null           If "value" for entry is null, then default will be used
     * null_disabled  boolean            false          If "value" for entry is null, then use this for "disabled"
     * null_readonly  boolean            false          If "value" for entry is null, then use this for "readonly"
     * null_type      boolean            false          If "value" for entry is null, then use this for "type"
     *
     * @var array
     */
    protected array $source = [];

    /**
     * Restrictions for within what directories paths must exist
     *
     * @var PhoDirectoryInterface|array|null $in_directories
     */
    protected PhoDirectoryInterface|array|null $in_directories = null;


    /**
     * UsesNewColumn class constructor
     *
     * @param string|null $column
     */
    public function __construct(?string $column = null)
    {
        $this->setColumn($column);
    }


    /**
     * Returns a new static object
     *
     * @param string|null $column
     *
     * @return DefinitionInterface
     */
    public static function new(?string $column = null): DefinitionInterface
    {
        return new static($column);
    }


    /**
     * Returns the in_directories restrictions for this definition
     *
     * @return PhoDirectoryInterface|array|null
     */
    public function getInDirectories(): PhoDirectoryInterface|array|null
    {
        return $this->in_directories;
    }


    /**
     * Sets the in_directories restrictions for this definition
     *
     * @param PhoDirectoryInterface|array|null $in_directories
     *
     * @todo Add validations!
     * @return static
     */
    public function setInDirectories(PhoDirectoryInterface|array|null $in_directories): static
    {
        $this->in_directories = $in_directories;

        return $this;
    }


    /**
     * Sets the column name for this definition
     *
     * @param string|null $column
     *
     * @return static
     */
    public function setColumn(?string $column): static
    {
        return $this->setKey($column, 'column');
    }


    /**
     * Add specified value for the specified key for this DataEntry column
     *
     * @param mixed  $value
     * @param string $key
     * @param bool   $trim
     *
     * @return static
     */
    public function setKey(mixed $value, string $key, bool $trim = true): static
    {
        if (is_string($value) and $trim) {
            // Auto trim all string values
            $value = trim($value);
        }

        $this->source[$key] = $value;

        return $this;
    }


    /**
     * Returns the query builder from the data entry
     *
     * @return QueryBuilderInterface
     */
    public function getQueryBuilderObject(): QueryBuilderInterface
    {
        return $this->_data_entry->getQueryBuilderObject();
    }


    /**
     * Modify the contents of the query builder through a callback function
     *
     * @param callable $callback
     *
     * @return static
     */
    public function modifyQueryBuilder(callable $callback): static
    {
        if (empty($this->query_builder_modifications)) {
            $this->query_builder_modifications = [];
        }

        $this->query_builder_modifications[] = $callback;

        if ($this->_data_entry) {
            return $this->applyQueryBuilderModifications();
        }

        return $this;
    }


    /**
     * Applies the requested modifications to the internal QueryBuilder of the linked DataEntry
     *
     * If no DataEntry object has been linked yet to this Definition, the modification(s) will be stored in an internal
     * array and be applied as soon as the DataEntry is set
     *
     * @return static
     */
    protected function applyQueryBuilderModifications(): static
    {
        if (isset($this->query_builder_modifications)) {
            foreach ($this->query_builder_modifications as $callback) {
                $callback($this->_data_entry->getQueryBuilderObject());
            }

            unset($this->query_builder_modifications);
        }

        return $this;
    }


    /**
     * Sets the data entry
     *
     * @note Will immediately apply QueryBuilder modifications on the DataEntry
     *
     * @param DataEntryInterface|null $_data_entry
     *
     * @return static
     */
    public function setDataEntryObject(?DataEntryInterface $_data_entry): static
    {
        $this->__setDataEntry($_data_entry);
        return $this->applyQueryBuilderModifications();
    }


    /**
     * Returns the properties for this definition
     *
     * @return array|null
     */
    public function getProperties(): ?array
    {
        return get_safe_typed('array', $this->source, 'properties');
    }


    /**
     * Returns the value for the requested property key, or NULL if it does not exist
     *
     * @param string|float|int $key
     *
     * @return mixed
     */
    public function getProperty(string|float|int $key): mixed
    {
        if (array_key_exists('properties', $this->source)) {
            if (array_key_exists($key, $this->source['properties'])) {
                $return = $this->source['properties'][$key];

                if (is_callable($return)) {
                    return $return();
                }

                return $return;
            }
        }

        return null;
    }


    /**
     * Sets the value for the requested property key
     *
     * @param mixed            $value
     * @param string|float|int $key
     *
     * @return mixed
     */
    public function addProperty(mixed $value, string|float|int $key): static
    {
        if (!array_key_exists('properties', $this->source)) {
            $this->source['properties'] = [];
        }

        $this->source['properties'][$key] = $value;
        return $this;
    }


    /**
     * Sets the properties for this definition
     *
     * @param array|null $properties
     *
     * @return static
     */
    public function setProperties(?array $properties): static
    {
        return $this->setKey($properties, 'properties', false);
    }


    /**
     * Returns the value for the requested event key, or NULL if it does not exist
     *
     * @param string|float|int $key
     *
     * @return mixed
     */
    public function getEventHandler(string|float|int $key): mixed
    {
        if (array_key_exists('event_handlers', $this->source)) {
            if (array_key_exists($key, $this->source['event_handlers'])) {
                $return = $this->source['event_handlers'][$key];

                if (is_callable($return)) {
                    return $return($this);
                }

                return $return;
            }
        }

        return null;
    }


    /**
     * Sets the value for the requested property key
     *
     * @param mixed            $value
     * @param string|float|int $key
     *
     * @return mixed
     */
    public function addEventHandler(mixed $value, string|float|int $key): static
    {
        if (!array_key_exists('event_handlers', $this->source)) {
            $this->source['event_handlers'] = [];
        }

        $this->source['event_handlers'][$key] = $value;
        return $this;
    }


    /**
     * Returns all event handlers for this object
     *
     * @return array|null
     */
    public function getEventHandlers(): ?array
    {
        if (array_key_exists('event_handlers', $this->source)) {
            return $this->source['event_handlers'];
        }

        return null;
    }


    /**
     * Sets all event handlers for this object
     *
     * @param array|null $handlers
     *
     * @return Definition
     */
    public function setEventHandlers(?array $handlers): static
    {
        $this->source['event_handlers'] = $handlers;
        return $this;
    }


    /**
     * Returns the prefix automatically added to this column name
     *
     * @return string|null
     */
    public function getPrefix(): ?string
    {
        return get_safe_typed('string', $this->source, 'prefix');
    }


    /**
     * Sets the prefix automatically added to this column name
     *
     * @param string|null $prefix
     *
     * @return static
     */
    public function setPrefix(?string $prefix): static
    {
        return $this->setKey($prefix, 'prefix', false);
    }


    /**
     * Returns the suffix automatically added to this column name
     *
     * @return string|null
     */
    public function getSuffix(): ?string
    {
        return get_safe_typed('string', $this->source, 'suffix');
    }


    /**
     * Sets the suffix automatically added to this column name
     *
     * @param string|null $suffix
     *
     * @return static
     */
    public function setSuffix(?string $suffix): static
    {
        return $this->setKey($suffix, 'suffix', false);
    }


    /**
     * Returns if this column should have unique entries or not
     *
     * @return string|null
     */
    public function getUnique(): ?string
    {
        return get_safe_typed('string', $this->source, 'unique');
    }


    /**
     * Returns the connector used to check for unique columns
     *
     * @return ConnectorInterface|null
     */
    public function getUniqueConnector(): ?ConnectorInterface
    {
        return get_safe_typed(ConnectorInterface::class, $this->source, 'unique_connector');
    }


    /**
     * Sets if this column should have unique entries or not
     *
     * @param string|null             $failure
     * @param ConnectorInterface|null $_connector
     *
     * @return static
     */
    public function setUnique(?string $failure = null, ?ConnectorInterface $_connector = null): static
    {
        $this->addValidationFunction(function (ValidatorInterface $_validator) use ($failure, $_connector) {
            $_validator->isUnique($failure, $_connector);
        }, 'unique');

        return $this->setKey($failure    , 'unique');
    }


    /**
     * Returns if this column should ignore validation
     *
     * @return bool
     */
    public function getNoValidation(): bool
    {
        return get_safe_typed('bool', $this->source, 'no_validation', false);
    }


    /**
     * Sets if this column should ignore validation
     *
     * @param int|bool $no_validation
     *
     * @return static
     */
    public function setNoValidation(int|bool $no_validation): static
    {
        $no_validation = (bool) $no_validation;

        if ($no_validation) {
            $this->addValidationFunction(function (ValidatorInterface $_validator) {
                $_validator->doNotValidate();
            }, 'no_validation');
        }

        return $this->setKey($no_validation, 'no_validation');
    }


    /**
     * Returns true if this component has content before this component
     *
     * @return bool
     */
    public function hasBeforeContent(): bool
    {
        return (bool) $this->getBeforeContent();
    }


    /**
     * Returns the content before this component, if any
     *
     * @return array
     */
    public function getBeforeContent(): array
    {
        return get_safe_typed('array', $this->source, 'before_content', []);
    }


    /**
     * Sets the content before this component
     *
     * @param IteratorInterface|RenderInterface|array|callable|string|null $before_content
     *
     * @return static
     */
    public function setBeforeContent(IteratorInterface|RenderInterface|array|callable|string|null $before_content): static
    {
        return $this->setKey([], 'before_content', false)
                    ->addBeforeContent(function () use ($before_content) {
                        return $before_content;
                    });
    }


    /**
     * Adds the content before this component
     *
     * @param IteratorInterface|RenderInterface|array|callable|string|null $before_content
     *
     * @return static
     */
    public function addBeforeContent(IteratorInterface|RenderInterface|array|callable|string|null $before_content): static
    {
        $before_current   = $this->getBeforeContent();
        $before_current[] = $before_content;

        return $this->setKey($before_current, 'before_content', false);
    }


    /**
     * Returns true if this component has content after this component
     *
     * @return bool
     */
    public function hasAfterContent(): bool
    {
        return (bool) $this->getAfterContent();
    }


    /**
     * Returns the content after this component, if any
     *
     * @return array
     */
    public function getAfterContent(): array
    {
        return get_safe_typed('array', $this->source, 'after_content', []);
    }


    /**
     * Sets the content after this component
     *
     * @param RenderInterface|array|callable|string|null $after_content
     *
     * @return static
     */
    public function setAfterContent(RenderInterface|array|callable|string|null $after_content): static
    {
        return $this->setKey([], 'after_content', false)
                    ->addAfterContent(function () use ($after_content) {
                        return $after_content;
                    });
    }


    /**
     * Adds the content after this component
     *
     * @param RenderInterface|array|callable|string|null $after_content
     *
     * @return static
     */
    public function addAfterContent(RenderInterface|array|callable|string|null $after_content): static
    {
        $after_current   = $this->getAfterContent();
        $after_current[] = $after_content;

        return $this->setKey($after_current, 'after_content', false);
    }


    /**
     * Returns if this column is rendered as HTML or not
     *
     * If false, the column will not be rendered and sent to the client, and typically will be modified through a
     * virtual column instead, and will not be validated nor copied in DataEntry::apply()
     *
     * @note Defaults to true
     *
     * @param bool $execute_if_callback Will execute the "render" flag automatically if it is callable, and then return
     *                                  the true / false result
     *
     * @return callable|bool|null
     * @see  Definition::getVirtual()
     */
    public function getRender(bool $execute_if_callback = true): callable|bool|null
    {
        $return = get_safe_typed('boolean|closure', $this->source, 'render', true);

        if ($execute_if_callback and is_callable($return)) {
            $return = $return();

            check_datatype($return, 'boolean', tr('Definition->getRender() callback must return a boolean value but returned ":has" instead', [
                ':has'  => gettype($return),
            ]));
        }

        return $return;
    }


    /**
     * Returns if this column is rendered as HTML or not
     *
     * If false, the column will not be rendered and sent to the client, and typically will be modified through a
     * virtual column instead, and will not be validated nor copied in DataEntry::apply()
     *
     * @note Defaults to true
     * @see  Definition::setVirtual()
     *
     * @param callable|bool|null $value
     *
     * @return static
     */
    public function setRender(callable|bool|null $value): static
    {
        if ($value === null) {
            // Default
            $value = true;
        }

        return $this->setKey($value, 'render');
    }


    /**
     * Returns if this column is forced processed or not
     *
     * @note   Defaults to true
     *
     * @return bool|null
     *
     * @see    Definition::getVirtual()
     */
    public function getForceValidations(): ?bool
    {
        return get_safe_typed('bool', $this->source, 'force_validations', false);
    }


    /**
     * Sets if this column is forced processed or not
     *
     * @note Defaults to false
     *
     * @param bool|null $value
     *
     * @return static
     * @see  Definition::setVirtual()
     */
    public function setForceValidations(?bool $value): static
    {
        if ($value === null) {
            // Default
            $value = false;
        }

        return $this->setKey($value, 'force_validations');
    }


    /**
     * Returns if this column contains data that should be processed
     *
     * @note Defaults to true
     * @return bool|null
     * @see  Definition::getVirtual()
     */
    public function getContainsData(): ?bool
    {
        return get_safe_typed('bool', $this->source, 'contains_data', true);
    }


    /**
     * Sets if this column contains data that should be processed
     *
     * @note Defaults to true
     *
     * @param bool $value
     *
     * @return static
     * @see  Definition::setVirtual()
     */
    public function setContainsData(bool $value): static
    {
        return $this->setKey($value, 'contains_data');
    }


    /**
     * Returns if this column is visible in HTML clients
     *
     * If false, the column will have the "invisible" class added
     *
     * @note Defaults to true
     * @return bool|null
     * @see  Definition::getVirtual()
     */
    public function getVisible(): ?bool
    {
        return get_safe_typed('bool', $this->source, 'visible', true);
    }


    /**
     * Sets if this column is visible in HTML clients
     *
     * If false, the column will have the "invisible" class added
     *
     * @note Defaults to true
     *
     * @param bool|null $value
     *
     * @return static
     * @see  Definition::setVirtual()
     */
    public function setVisible(?bool $value): static
    {
        if ($value === null) {
            // Default
            $value = true;
        }

        return $this->setKey($value, 'visible');
    }


    /**
     * Returns if this column is displayed in HTML clients
     *
     * If false, the column will have the "d-none" class added
     *
     * @note Defaults to true
     * @return bool|null
     * @see  Definition::getVirtual()
     */
    public function getDisplay(): ?bool
    {
        return get_safe_typed('bool', $this->source, 'display', true);
    }


    /**
     * Sets if this column is displayed in HTML clients
     *
     * If false, the column will have the "d-none" class added
     *
     * @note Defaults to true
     *
     * @param bool|null $value
     *
     * @return static
     * @see  Definition::setVirtual()
     */
    public function setDisplay(?bool $value): static
    {
        if ($value === null) {
            // Default
            $value = true;
        }

        return $this->setKey($value, 'display');
    }


    /**
     * Returns whether the clear button is enabled for this definition
     *
     * @return bool
     */
    public function getClearButton(): bool
    {
        return get_safe_typed('bool', $this->source, 'clear_button', false);
    }


    /**
     * Enables a clear button for this definition. The definition must be of an input type that supports this
     *
     * @param bool $value
     *
     * @return static
     */
    public function setClearButton(bool $value): static
    {
        $input = $this->getInputType();

        switch ($input) {
            // These are the input types that support clear button
            case EnumInputType::auto_suggest:
                // No break
            case EnumInputType::text:
                // No break
            case EnumInputType::date:
                // No break
            case EnumInputType::username:
                // No break
            case EnumInputType::name:
                break;

            default:
                // Throw an exception for all other input types
                throw new ValidationFailedException(ts('The input type ":input" does not support a clear button', [
                    ':input' => $input
                ]));
        }

        if ($value) {
            $this->setKey(true, 'clear_button');
        }

        return $this;
    }


    /**
     * Adds the specified HTML classes to the DataEntryForm object
     *
     * @note When specifying multiple classes in a string, make sure they are space separated!
     *
     * @param IteratorInterface|callable|array|string|null $value
     * @param bool                                         $skip_null_values
     *
     * @return static
     * @see  Definition::setVirtual()
     */
    public function addClasses(IteratorInterface|callable|array|string|null $value, bool $skip_null_values = true): static
    {
        if (($value !== null) or !$skip_null_values) {
            $value = Arrays::force($value, ' ');
            $value = array_merge($this->getClasses(), $value);

            return $this->setKey($value, 'classes');
        }

        return $this;
    }


    /**
     * Removes the specified HTML classes from the DataEntryForm object
     *
     * @note When specifying multiple classes in a string, make sure they are space separated!
     *
     * @param array|string $value
     *
     * @return static
     * @see  Definition::setVirtual()
     */
    public function removeClasses(array|string $value): static
    {
        $value = Arrays::force($value, ' ');
        $value = Arrays::removeValues($this->getClasses(), $value);

        return $this->setKey($value, 'classes');
    }


    /**
     * Returns the extra HTML classes for this DataEntryForm object
     *
     * @return array
     * @see Definition::getVirtual()
     */
    public function getClasses(): array
    {
        return get_safe_typed('array', $this->source, 'classes', []);
    }


    /**
     * Returns if this definition is for the specified column
     *
     * @param string|null $column
     *
     * @return bool
     */
    public function isColumn(?string $column): bool
    {
        return ($this->getColumn() === $column);
    }


    /**
     * Sets the column name for this definition
     *
     * @return string|null
     */
    public function getColumn(): ?string
    {
        return get_safe_typed('string', $this->source, 'column');
    }


    /**
     * Returns true if this Definition is for the specified column
     *
     * @param string|null $column The column name to test
     *
     * @return bool
     */
    public function hasColumn(?string $column): bool
    {
        return $this->getColumn() === $column;
    }


    /**
     * Sets the full element name for this definition
     *
     * @return string|null
     */
    public function getName(): ?string
    {
        return $this->getPrefix() . $this->getColumn();
    }


    /**
     * Sets specified HTML classes to the DataEntryForm object
     *
     * @note When specifying multiple classes in a string, make sure they are space separated!
     *
     * @param IteratorInterface|callable|array|string $value
     *
     * @return static
     * @see  Definition::setVirtual()
     */
    public function setClasses(IteratorInterface|callable|array|string $value): static
    {
        if ($value instanceof IteratorInterface) {
            $value = $value->getSource();
        }

        return $this->setKey(Arrays::force($value, ' '), 'classes');
    }


    /**
     * Returns the internal definitions for this column
     *
     * @return array
     */
    public function getDefinitionSource(): array
    {
        return $this->source;
    }


    /**
     * Returns the entry with the specified identifier
     *
     * @param Stringable|string|float|int $key
     * @param mixed                       $default
     * @param bool|null                   $exception
     *
     * @return mixed
     */
    #[ReturnTypeWillChange] public function get(Stringable|string|float|int $key, mixed $default = null, ?bool $exception = null): mixed
    {
        // Does this entry exist?
        if (array_key_exists($key, $this->source)) {
            return $this->source[$key];
        }

        if ($exception) {
            throw new NotExistsException(tr('Key ":key" does not exist in this ":class" DataIterator', [
                ':key'   => $key,
                ':class' => static::class,
            ]));
        }

        return null;
    }


    /**
     * Sets the specified definition rule directly
     *
     * @param mixed $value
     * @param Stringable|string|float|int $key
     *
     * @return static
     */
    public function set(mixed $value, Stringable|string|float|int $key): static
    {
        $this->source[$key] = $value;
        return $this;
    }


    /**
     * Sets all the internal definitions for this column in one go
     *
     * @param IteratorInterface|PDOStatement|array|string|null $source
     * @param array|null                                       $execute
     *
     * @return static
     */
    public function setDefinitionSource(IteratorInterface|PDOStatement|array|string|null $source = null, array|null $execute = null): static
    {
        throw new DefinitionException(ts('Setting class ":class" Definition object source directly is not supported', [
            ':class' => $this->_data_entry ? get_class($this->_data_entry) : 'N/A',
        ]));
    }


    /**
     * Returns the extra HTML data for this DataEntryForm object
     *
     * @return array
     */
    public function getData(): array
    {
        return get_safe_typed('array', $this->source, 'data', []);
    }


    /**
     * Adds the specified HTML data to the DataEntryForm object
     *
     * @param callable|array|string|null $value
     * @param string                     $key
     * @param bool                       $skip_null_values
     *
     * @return static
     */
    public function addData(callable|array|string|null $value, string $key, bool $skip_null_values = true): static
    {
        if (($value !== null) or !$skip_null_values) {
            if (!isset($this->source['data'])) {
                $this->source['data'] = [];
            }

            $this->source['data'][$key] = $value;
        }

        return $this;
    }


    /**
     * Sets specified HTML data to the DataEntryForm object
     *
     * @param IteratorInterface|callable|array $value
     * @param bool                             $strict
     *
     * @return static
     */
    public function setData(IteratorInterface|callable|array $value, bool $strict = true): static
    {
        if ($value instanceof IteratorInterface) {
            $value = $value->getSource();
        }

        $this->addValidationFunction(function (ValidatorInterface $_validator) use ($value, $strict) {
            $_validator->isInArray($value, $strict);
        }, 'data');

        return $this->setKey($value, 'data');
    }


    /**
     * Returns the Scripts object for this DataEntry Definition
     *
     * @param bool $auto_initialize
     *
     * @return ScriptsInterface|null
     */
    public function getScriptsObject(bool $auto_initialize = false): ?ScriptsInterface
    {
        $return = get_safe_typed(ScriptsInterface::class, $this->source, 'scripts');

        if ($return === null) {
            if ($auto_initialize) {
                // Initialize the Scripts object
                return $this->setScriptsObject(new Scripts())
                            ->getScriptsObject();
            }
        }

        return $return;
    }


    /**
     * Sets the Scripts object for this DataEntry Definition
     *
     * @param ScriptsInterface|null $scripts
     *
     * @return static
     */
    public function setScriptsObject(?ScriptsInterface $scripts): static
    {
        return $this->setKey($scripts, 'scripts');
    }


    /**
     * Adds the specified Script object callbacks to this DataEntry Definition
     *
     * @param callable|null $script
     *
     * @return static
     */
    public function addScriptObjectCallback(?callable $script): static
    {
        $this->getScriptsObject(true)->add($script);
        return $this;
    }


    /**
     * Adds the specified script(s) to this class
     *
     * @param ScriptInterface|ScriptsInterface|callable|null $_scripts
     *
     * @return static
     */
    public function addScriptObject(ScriptsInterface|ScriptInterface|callable|null $_scripts): static
    {
        if ($_scripts instanceof ScriptsInterface) {
            foreach ($_scripts as $_script) {
                $this->addScriptObject($_script);
            }

        } else {
            $this->getScriptsObject(true)->add($_scripts);
        }

        return $this;
    }


    /**
     * Returns the extra HTML aria for this DataEntryForm object
     *
     * @return array
     */
    public function getAria(): array
    {
        return get_safe_typed('array', $this->source, 'aria', []);
    }


    /**
     * Adds the specified HTML aria to the DataEntryForm object
     *
     * @param callable|array|string|null $value
     * @param string                     $key
     * @param bool                       $skip_null_values
     *
     * @return static
     */
    public function addAria(callable|array|string|null $value, string $key, bool $skip_null_values = true): static
    {
        if (($value !== null) or !$skip_null_values) {
            if (!isset($this->source[$key])) {
                $this->source['aria'] = [];
            }

            $this->source['aria'][$key] = $value;
        }

        return $this;
    }


    /**
     * Sets specified HTML aria to the DataEntryForm object
     *
     * @param IteratorInterface|callable|array $value
     *
     * @return static
     */
    public function setAria(IteratorInterface|callable|array $value): static
    {
        if ($value instanceof IteratorInterface) {
            $value = $value->getSource();
        }

        return $this->setKey($value, 'aria');
    }


    /**
     * Returns if this column will not set the DataEntry to "modified" state when changed
     *
     * @note Defaults to true
     * @return bool|null
     */
    public function getIgnoreModify(): ?bool
    {
        return get_safe_typed('bool', $this->source, 'ignore_modify', false);
    }


    /**
     * Sets if this column will not set the DataEntry to "modified" state when changed
     *
     * @note Defaults to false
     *
     * @param bool|null $value
     *
     * @return static
     */
    public function setIgnoreModify(?bool $value): static
    {
        return $this->setKey((bool) $value, 'ignore_modify');
    }


    /**
     * Returns if this column is virtual
     *
     * If this column is virtual, it will be visible and can be manipulated but will have no direct database entry.
     * Instead, it will modify a different column. This is (for example) used in an entry that uses countries_id which
     * will be invisible whilst the virtual column "country" will modify countries_id
     *
     * @note Defaults to false
     * @return bool|null
     * @see  Definition::getRender()
     */
    public function getVirtual(): ?bool
    {
        return get_safe_typed('bool', $this->source, 'virtual', false);
    }


    /**
     * Sets if this column is virtual
     *
     * If this column is virtual, it will be visible and can be manipulated but will have no direct database entry.
     * Instead, it will modify a different column. This is (for example) used in an entry that uses countries_id which
     * will be invisible whilst the virtual column "country" will modify countries_id
     *
     * @note Defaults to false
     *
     * @param bool|null   $value
     * @param string|null $linked_to
     *
     * @return static
     * @see  Definition::setRender()
     */
    public function setVirtual(?bool $value, ?string $linked_to = null): static
    {
        if ($linked_to) {
            $this->setLinkedTo($linked_to);
        }

        return $this->setKey((bool) $value, 'virtual');
    }


    /**
     * Sets if this column is linked_to another column
     * *
     * * If this column is linked_to a different column, it will NOT try to use its data if this column is NULL and the
     * * other column has a value
     *
     * @return string|null
     * @see  Definition::getRender()
     */
    public function getLinkedTo(): ?string
    {
        return get_safe_typed('bool', $this->source, 'linked_to');
    }


    /**
     * Sets if this column is linked_to another column
     *
     * If this column is linked_to a different column, it will NOT try to use its data if this column is NULL and the
     * other column has a value
     *
     * @param string|null $linked_to
     *
     * @return static
     * @see  Definition::setRender()
     */
    public function setLinkedTo(?string $linked_to = null): static
    {
        return $this->setKey($linked_to, 'linked_to');
    }


    /**
     * Returns if this column is ignored
     *
     * If this column is ignored, it will be accepted (and not cause validation exceptions by existing) but will be
     *  completely ignored. It will not generate any HTML, or allow it self to be saved, and the columns will not be
     *  stored in the source
     *
     * @note Defaults to false
     * @return bool|null
     * @see  Definition::getRender()
     */
    public function getIgnored(): ?bool
    {
        return get_safe_typed('bool', $this->source, 'ignored', false);
    }


    /**
     * Sets if this column is ignored
     *
     * If this column is ignored, it will be accepted (and not cause validation exceptions by existing) but will be
     * completely ignored. It will not generate any HTML, or allow it self to be saved, and the columns will not be
     * stored in the source
     *
     * @note Defaults to false
     *
     * @param bool|null $value
     *
     * @return static
     * @see  Definition::setRender()
     */
    public function setIgnored(?bool $value): static
    {
        return $this->setKey((bool) $value, 'ignored');
    }


    /**
     * Returns if this column updates directly, bypassing DataEntry::setSourceValue()
     *
     * @note Defaults to false
     * @return bool|null
     * @see  Definition::getRender()
     */
    public function getDirectUpdate(): ?bool
    {
        return get_safe_typed('bool', $this->source, 'direct_update', false);
    }


    /**
     * Sets if this column updates directly, bypassing DataEntry::setSourceValue()
     *
     * @note Defaults to false
     *
     * @param bool|null $value
     *
     * @return static
     * @see  Definition::setRender()
     */
    public function setDirectUpdate(?bool $value): static
    {
        return $this->setKey((bool) $value, 'direct_update');
    }


    /**
     * Sets static value for this column
     *
     * @param Stringable|callable|string|float|int|bool|null $value
     * @param bool                                           $only_when_new = false
     *
     * @return static
     */
    public function setValue(Stringable|callable|string|float|int|bool|null $value, bool $only_when_new = false): static
    {
        if ($only_when_new and !$this->_data_entry->isNew()) {
            // Do not set this value, only set it on new entries
            return $this;
        }

        if ($value instanceof RenderInterface) {
            $value = $value->render();
        }

        return $this->setKey($value, 'value');
    }


    /**
     * Returns the autofocus for this column
     *
     * @return bool
     */
    public function getAutoFocus(): bool
    {
        return get_safe_typed('bool', $this->source, 'auto_focus', false);
    }


    /**
     * Sets the autofocus for this column
     *
     * @param bool $auto_focus
     *
     * @return static
     */
    public function setAutoFocus(bool $auto_focus): static
    {
        return $this->setKey($auto_focus, 'auto_focus');
    }


    /**
     * Returns the HTML client element to be used for this column
     *
     * @return EnumElement|null
     */
    public function getElement(): EnumElement|null
    {
        return get_safe_typed('enum', $this->source, 'element');
    }


    /**
     * Sets the HTML element to be used for this column
     *
     * @param EnumElement|null $value           The element type for this field
     * @param bool             $add_validations If true will add basic text validations
     *
     * @return static
     */
    public function setElement(EnumElement|null $value, bool $add_validations = true): static
    {
        if ($add_validations) {
            switch ($value) {
                case EnumElement::textarea:
                    $this->addValidationFunction(function (ValidatorInterface $_validator) {
                        $_validator->sanitizeTrim();
                        // Validate textarea strings

                        if ($this->getMinLength()) {
                            $_validator->hasMinCharacters($this->getMinLength());
                        }

                        if ($this->getMaxLength()) {
                            $_validator->hasMaxCharacters($this->getMaxLength());
                        }
                    }, 'element');
            }
        }

        return $this->setKey($value, 'element');
    }


    /**
     * Returns the HTML content to be shown for this column
     *
     * @return RenderInterface|callable|string|null
     */
    public function getOutput(): RenderInterface|callable|string|null
    {
        return get_safe_typed(RenderInterface::class . '|callable|string', $this->source, 'output');
    }


    /**
     * Sets the HTML content to be shown for this column
     *
     * @param RenderInterface|callable|string|float|int|null $content
     * @param bool                                           $make_safe
     *
     * @return static
     */
    public function setOutput(RenderInterface|callable|string|float|int|null $content, bool $make_safe = false): static
    {
        if ($make_safe and !is_callable($content)) {
            $content = Html::safe($content);
        }

        return $this->setKey($content, 'output');
    }


    /**
     * Returns the HTML content to be shown for this column
     *
     * @return RenderInterface|callable|string|null
     */
    public function getContent(): RenderInterface|callable|string|null
    {
        return get_safe_typed(RenderInterface::class . '|callable|string', $this->source, 'content');
    }


    /**
     * Sets the HTML content to be shown for this column
     *
     * @param RenderInterface|callable|string|float|int|null $content
     * @param bool                                           $make_safe
     *
     * @return static
     */
    public function setContent(RenderInterface|callable|string|float|int|null $content, bool $make_safe = false): static
    {
        if ($make_safe and !is_callable($content)) {
            $content = Html::safe($content);
        }

        return $this->setKey($content, 'content');
    }


    /**
     * Returns the pre_render_functions for this column
     *
     * @return array|null
     */
    public function getPreRenderFunctions(): ?array
    {
        return get_safe_typed('array', $this->source, 'pre_render_functions');
    }


    /**
     * Sets the pre_render_functions for this column
     *
     * @param array|callable|null $value
     *
     * @return static
     */
    public function setPreRenderFunctions(array|callable|null $value): static
    {
        if (is_array($value)) {
            foreach ($value as $function) {
                if (!is_callable($function)) {
                    throw new OutOfBoundsException(tr('Cannot add pre-render function ":function", it is not a function', [
                        ':function' => $function
                    ]));
                }
            }
        }

        return $this->setKey($value, 'pre_render_functions');
    }


    /**
     * Adds the pre_render_functions for this column
     *
     * @param array|callable|null $value
     *
     * @return static
     */
    public function addPreRenderFunctions(array|callable|null $value): static
    {
        if (!is_array($value)) {
            $value = [$value];
        }

        return $this->setPreRenderFunctions(array_replace($this->getPreRenderFunctions() ?? [], $value));
    }


    /**
     * Clears the pre_render_functions for this column
     *
     * @param callable|null $value
     *
     * @return static
     */
    public function clearPreRenderFunctions($value): static
    {
        return $this->setKey(null, 'pre_render_functions');
    }


    /**
     * Returns the pre_save_functions for this column
     *
     * @return array|null
     */
    public function getPreSaveFunctions(): ?array
    {
        return get_safe_typed('array', $this->source, 'pre_save_functions');
    }


    /**
     * Sets the pre_save_functions for this column
     *
     * @param array|callable|null $value
     *
     * @return static
     */
    public function setPreSaveFunctions(array|callable|null $value): static
    {
        if (is_array($value)) {
            foreach ($value as $function) {
                if (!is_callable($function)) {
                    throw new OutOfBoundsException(tr('Cannot add pre-save function ":function", it is not a function', [
                        ':function' => $function
                    ]));
                }
            }
        }

        return $this->setKey($value, 'pre_save_functions');
    }


    /**
     * Adds the pre_save_functions for this column
     *
     * @param array|callable|null $value
     *
     * @return static
     */
    public function addPreSaveFunctions(array|callable|null $value): static
    {
        if (!is_array($value)) {
            $value = [$value];
        }

        return $this->setPreSaveFunctions(array_replace($this->getPreSaveFunctions() ?? [], $value));
    }


    /**
     * Clears the pre_save_functions for this column
     *
     * @param callable|null $value
     *
     * @return static
     */
    public function clearPreSaveFunctions($value): static
    {
        return $this->setKey(null, 'pre_save_functions');
    }


    /**
     * Returns true if the input type is scalar, false if it is not
     *
     * @return bool
     */
    public function inputTypeIsScalar(): bool
    {
        switch ($this->getInputType()?->value) {
            case 'array_json':
                return false;

            default:
                return true;
        }
    }


    /**
     * Returns the required datatype for this definition
     *
     * @return string|null
     */
    public function getDatatype(): ?string
    {
        return match ($this->getElement()) {
            EnumElement::textarea => 'string',
            EnumElement::select   => 'int',
            EnumElement::input    => match ($this->getInputType()) {
                EnumInputType::boolean => 'boolean',
                EnumInputType::float   => 'float',
                EnumInputType::negativeInteger,
                EnumInputType::positiveInteger,
                EnumInputType::number,
                EnumInputType::dbid,
                EnumInputType::year,
                EnumInputType::month,
                EnumInputType::week,
                EnumInputType::day     => 'int',
                default                => 'string',
            },
            default               => null,
        };
    }


    /**
     * Returns true if this definition has the specified input type
     *
     * @param EnumInputType $type
     *
     * @return bool
     */
    public function hasInputType(EnumInputType $type): bool
    {
        return $this->getInputType() === $type;
    }


    /**
     * Returns true if this definition has the specified real input type
     *
     * @param EnumInputType $type
     *
     * @return bool
     */
    public function hasRealInputType(EnumInputType $type): bool
    {
        return $this->getRealInputType() === $type;
    }


    /**
     * Sets the type of input element.
     *
     * @return EnumInputType
     *
     * @throws DefinitionException
     */
    public function getInputType(): EnumInputType
    {
        $return = $this->getKey('type');

        if ($return === null) {
            return EnumInputType::text;
        }

        try {
            return EnumInputType::from($return);

        } catch (Throwable $e) {
            if (str_contains($e->getMessage(), 'is not a valid backing value for enum')) {
                // So the input type is not from InputTypeInterface, it must be from EnumInputType
                return EnumInputType::from($return);
            }

            // WTF else could possibly have happened?
            throw new DefinitionException(tr('Encountered invalid EnumInputType ":value"', [
                'value' => $return
            ]), $e);
        }
    }


    /**
     * Add specified value for the specified key for this DataEntry column
     *
     * @param string $key
     *
     * @return mixed
     */
    public function getKey(string $key): mixed
    {
        return array_get_safe($this->source, $key);
    }


    /**
     * Ensures the input type has been set to the default
     *
     * @param EnumInputType $value
     *
     * @return static
     */
    protected function ensureInputType(EnumInputType $value): static
    {
        if (!$this->getKey('type') and !$this->getKey('element')) {
            $this->setElement(EnumElement::input);
            $this->setInputType($value);
        }

        return $this;
    }


    /**
     * Ensures the input type has been set to the default
     *
     * @param EnumElement $element
     *
     * @return static
     */
    protected function ensureElement(EnumElement $element): static
    {
        if (!$this->getKey('element')) {
            $this->setElement($element);
        }

        return $this;
    }


    /**
     * Sets the type of input element.
     *
     * @param EnumInputType|string|null $value
     *
     * @return static
     */
    public function setInputType(EnumInputType|string|null $value): static
    {
        if (is_string($value)) {
            // Convert the string input type to the correct EnumInputType
            try {
                $value = EnumInputType::from($value);

            } catch (ValueError) {
                try {
                    $value = EnumInputType::from($value);

                } catch (ValueError) {
                    throw new OutOfBoundsException(tr('Invalid input type ":type" specified', [
                        ':type' => $value,
                    ]));
                }
            }
        }

        if (!$value) {
            // NULL specified
            return $this->clearValidationFunctions()
                        ->setElement(null)
                        ->setKey(null, 'type');
        }

        $this->setRealInputType($value);

        // Apply default definitions for this input type
        switch ($value) {
            case EnumInputType::number:
                // Numbers should never be longer than 24 digits
                $this->setMaxLength(24)
                     ->setElement(EnumElement::input)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                        if ($this->getMin()) {
                            $_validator->isMoreThan($this->getMin(), true);
                        }

                        if ($this->getMax()) {
                             $_validator->isLessThan($this->getMax(), true);
                        }
                     }, 'number');
                break;

            case EnumInputType::year:
                $this->setElement(EnumElement::input)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                        if ($this->getMin() ?? 0) {
                            $_validator->isMoreThan($this->getMin() ?? 0, true);
                        }

                        if ($this->getMax() ?? 9999) {
                            $_validator->isLessThan($this->getMax() ?? 9999, true);
                        }
                     }, 'year');
                break;

            case EnumInputType::month:
                $this->setElement(EnumElement::input)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                        if ($this->getMin() ?? 1) {
                            $_validator->isMoreThan($this->getMin() ?? 1, true);
                        }

                        if ($this->getMax() ?? 12) {
                            $_validator->isLessThan($this->getMax() ?? 12, true);
                        }
                     }, 'month');
                break;

            case EnumInputType::week:
                $this->setElement(EnumElement::input)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                        if ($this->getMin() ?? 1) {
                            $_validator->isMoreThan($this->getMin() ?? 1, true);
                        }

                        if ($this->getMax() ?? 52) {
                            $_validator->isLessThan($this->getMax() ?? 52, true);
                        }
                     }, 'week');
                break;

            case EnumInputType::day:
                // Validate days
                $this->setElement(EnumElement::input)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                        if ($this->getMin() ?? 1) {
                            $_validator->isMoreThan($this->getMin() ?? 1, true);
                        }

                        if ($this->getMax() ?? 31) {
                            $_validator->isLessThan($this->getMax() ?? 31, true);
                        }
                     }, 'day');
                break;

            case EnumInputType::datetime_local:
                $this->setElement(EnumElement::input)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                         $_validator->sanitizeToDateTime();
                     }, 'datetime_local');
                break;

            case EnumInputType::date:
                $this->setElement(EnumElement::input)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                         $_validator->sanitizeToDate();
                     }, 'date');
                break;

            case EnumInputType::color:
                $this->setElement(EnumElement::input)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                         $_validator->isColor();
                     }, 'color');
                break;

            case EnumInputType::dbid:
                $value = EnumInputType::number;

                $this->setElement(EnumElement::input)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                         $_validator->isDbId();
                     }, 'dbid');
                break;

            case EnumInputType::natural:
                $value = EnumInputType::number;

                $this->setElement(EnumElement::input)
                     ->setKey($value->value, 'type')
                     ->setMin(0)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                         $_validator->isNatural();
                     }, 'natural');
                break;

            case EnumInputType::integer:
                $value = EnumInputType::number;

                $this->setElement(EnumElement::input)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                         $_validator->isInteger();
                     }, 'integer');
                break;

            case EnumInputType::positiveInteger:
                $value = EnumInputType::number;

                $this->setElement(EnumElement::input)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                         $_validator->isInteger()
                                   ->isMoreThan(0, true);
                     }, 'positive_integer');
                break;

            case EnumInputType::negativeInteger:
                $value = EnumInputType::number;

                $this->setElement(EnumElement::input)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                         $_validator->isInteger()
                                   ->isLessThan(0, true);
                     }, 'negative_integer');
                break;

            case EnumInputType::float:
                $value = EnumInputType::number;

                $this->setElement(EnumElement::input)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                         $_validator->isFloat();
                     }, 'float');
                break;

            case EnumInputType::name:
                $value = EnumInputType::text;

                $this->setElement(EnumElement::input)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                         $_validator->isName();
                     }, 'name');
                break;

            case EnumInputType::variable:
                $value = EnumInputType::text;
                break;

            case EnumInputType::email:
                $this->setElement(EnumElement::input)
                     ->setMaxLength(128)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                         $_validator->isEmail();
                     }, 'email');
                break;

            case EnumInputType::time:
                $this->setElement(EnumElement::input)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                         $_validator->isTime();
                     }, 'time');
                break;

            case EnumInputType::url:
                $value = EnumInputType::text;

                $this->setElement(EnumElement::input)
                     ->setMaxLength(2048)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                         $_validator->isUrl();
                     }, 'url');
                break;

            case EnumInputType::phone:
                // no break
            case EnumInputType::tel:
                $value = EnumInputType::tel;

                $this->setElement(EnumElement::input)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                         $_validator->sanitizePhoneNumber();
                     }, 'phone');
                break;

            case EnumInputType::phones:
                $value = EnumInputType::text;

                $this->setElement(EnumElement::input)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                         $_validator->isPhoneNumbers();
                     }, 'phones');
                break;

            case EnumInputType::username:
                $value = EnumInputType::text;

                $this->setElement(EnumElement::input)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                         $_validator->isUsername();
                     }, 'username');
                break;

            case EnumInputType::path:
                $value = EnumInputType::text;

                if (empty($this->in_directories) and empty($this->_restrictions)) {
                    throw new DefinitionException(tr('Cannot use EnumInputType::path without having first specified either "Definition::setInDirectories()" or "Definition::setRestrictionsObject()"', [
                        ':path'             => ':path',
                        ':setInDirectories' => ':setInDirectories',
                        ':setRestrictions'  => ':setRestrictions'
                    ]));
                }

                $this->setElement(EnumElement::input)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                         $_validator->setRestrictionsObject($this->_restrictions)
                                   ->isDirectory($this->in_directories);
                     }, 'path');
                break;

            case EnumInputType::file:
                $value = EnumInputType::text;

                if (empty($this->in_directories) and empty($this->_restrictions)) {
                    throw new DefinitionException(tr('Cannot use EnumInputType::path without having first specified either "Definition::setInDirectories()" or "Definition::setRestrictionsObject()"', [
                        ':path'             => ':path',
                        ':setInDirectories' => ':setInDirectories',
                        ':setRestrictions'  => ':setRestrictions'
                    ]));
                }

                $this->setElement(EnumElement::input)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                         $_validator->setRestrictionsObject($this->_restrictions)
                                   ->isFile($this->in_directories);
                     }, 'file');
                break;

            case EnumInputType::code:
                $value = EnumInputType::text;

                $this->setElement(EnumElement::input)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                         $_validator->isCode(null, null);
                     }, 'code');
                break;

            case EnumInputType::description:
                $this->setElement(EnumElement::textarea)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                        $_validator->sanitizeTrim();
                        // Validate textarea strings

                        if ($this->getMinLength()) {
                            $_validator->hasMinCharacters($this->getMinLength());
                        }

                        if ($this->getMaxLength()) {
                            $_validator->hasMaxCharacters($this->getMaxLength());
                        }

                        $_validator->isDescription();
                     }, 'description');

                // Do not set the value
                return $this;

            case EnumInputType::checkbox:
                // no break
            case EnumInputType::boolean:
                $value = EnumInputType::checkbox;

                $this->setElement(EnumElement::input)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                         $_validator->isBoolean();
                     }, 'boolean');
                break;

            case EnumInputType::array_json:
                $this->setElement(EnumElement::textarea, false)
                     ->clearValidationFunctions()
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
//                         $_validator->sanitizeEncodeJson();
                         // TODO Reenable some sort of validations! This field currently has ZERO validations? Seriously?
                         $_validator->doNotValidate();
                     }, 'array_json');
                break;

            case EnumInputType::array_serialized:
                $this->setElement(EnumElement::textarea)
                     ->clearValidationFunctions()
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
//                         $_validator->sanitizeEncodeSerialized();
                         // TODO Reenable some sort of validations! This field currently has ZERO validations? Seriously?
                         $_validator->doNotValidate();
                     }, 'array_serialized');
                break;

            case EnumInputType::button:
                // no break

            case EnumInputType::back_button:
                // no break

            case EnumInputType::save_button:
                // no break

            case EnumInputType::audit_button:
                // no break

            case EnumInputType::create_button:
                // no break

            case EnumInputType::delete_button:
                // no break

            case EnumInputType::undelete_button:
                // no break

            case EnumInputType::lock_button:
                // no break

            case EnumInputType::unlock_button:
                // no break

            case EnumInputType::submit:
                $this->setElement(EnumElement::input)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                         $_validator->hasMaxCharacters(255)->isVariable();
                     }, 'button');
                break;

            case EnumInputType::password:
                $this->setElement(EnumElement::input)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                        // Validate input text strings
                        $_validator->sanitizeTrim();

                        if ($this->getMinLength() ?? 4) {
                            $_validator->hasMinCharacters($this->getMinLength() ?? 4);
                        }

                        if ($this->getMaxLength() ?? 8192) {
                            $_validator->hasMaxCharacters($this->getMaxLength() ?? 8192);
                        }
                     }, 'password');
                break;

            case EnumInputType::select:
                $this->setElement(EnumElement::select)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                         $_validator->sanitizeTrim();
                     }, 'select');
                break;

            case EnumInputType::search:
                // no break
            case EnumInputType::text:
                // no break
            case EnumInputType::auto_suggest:
                $this->setElement(EnumElement::input)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                        // Validate input text strings
                        $_validator->sanitizeTrim();

                        if ($this->getMinLength()) {
                            $_validator->hasMinCharacters($this->getMinLength());
                        }

                        if ($this->getMaxLength()) {
                            $_validator->hasMaxCharacters($this->getMaxLength());
                        }

                        $_validator->isDescription();
                     }, 'auto_suggest');
                break;

            case EnumInputType::reset:
                // Reset button should never arrive
                $this->setElement(EnumElement::input)
                     ->addValidationFunction(function (ValidatorInterface $_validator) {
                         $_validator->addSoftFailure(tr('is not supported'));
                     }, 'reset');
                break;

            case EnumInputType::radio:
                $this->setElement(EnumElement::input);
                break;

            case EnumInputType::range:
                $this->setElement(EnumElement::input);
                break;

            case EnumInputType::hidden:
                $this->setElement(EnumElement::input);
                break;

            case EnumInputType::image:
                throw new UnderConstructionException('Input type EnumInputType::image is not yet supported');
        }

        return $this->setKey($value->value, 'type');
    }


    /**
     * Sets the real input type
     *
     * @param EnumInputType $value
     *
     * @return static
     */
    protected function setRealInputType(EnumInputType $value): static
    {
        return $this->setKey($value->value, 'real_type');
    }


    /**
     * Sets the real input type
     *
     * @return EnumInputType
     */
    protected function getRealInputType(): EnumInputType
    {
        $return = get_safe_typed('string', $this->source, 'real_type');

        if ($return === null) {
            return EnumInputType::text;
        }

        try {
            return EnumInputType::from($return);

        } catch (Throwable $e) {
            if (str_contains($e->getMessage(), 'is not a valid backing value for enum')) {
                // So the input type is not from InputTypeInterface, it must be from EnumInputType
                return EnumInputType::from($return);
            }

            // WTF else could possibly have happened?
            throw new DefinitionException(tr('Encountered invalid EnumInputType ":value"', [
                'value' => $return
            ]), $e);
        }
    }


    /**
     * Clears all currently existing validation functions for this definition
     *
     * @return static
     */
    public function clearValidationFunctions(): static
    {
        $this->_validations = [];
        return $this;
    }


    /**
     * Adds the specified validation function to the validation functions list for this definition
     *
     * @param callable    $function
     * @param bool        $set_content_test_done
     * @param string|null $name
     * @return static
     */
    public function addValidationFunction(callable $function, ?string $name = null, bool $set_content_test_done = false): static
    {
        $function = function (ValidatorInterface $_validator) use ($function, $set_content_test_done) {
            if ($set_content_test_done) {
                $_validator->setContentTestDone();
            }

            $function($_validator);
        };


        if ($name) {
            // Add the validation for this column, but wrap it in a lambda function that will also set content test as done
            $this->_validations[$name] = $function;

        } else {
            // Add the validation for this column, but wrap it in a lambda function that will also set content test as done
            $this->_validations[] = $function;
        }

        return $this;
    }


    /**
     * Returns the minimum value for number input elements
     *
     * @return float|int|null
     */
    public function getMin(): float|int|null
    {
        return get_safe_typed('float|int', $this->source, 'min');
    }


    /**
     * Set the minimum value for number input elements
     *
     * @param float|int|null $value
     * @param bool           $equal
     *
     * @return static
     */
    public function setMin(float|int|null $value, bool $equal = true): static
    {
        $this->ensureInputType(EnumInputType::number);
        $this->validateNumberTypeInput('min', $value);

        $this->addValidationFunction(function (ValidatorInterface $_validator) use ($value, $equal) {
            $_validator->isMoreThan($value, $equal);
        }, 'min');

        return $this->setKey($value, 'min');
    }


    /**
     * Returns the maximum value for number input elements
     *
     * @return float|int|null
     */
    public function getMax(): float|int|null
    {
        $this->ensureInputType(EnumInputType::number);
        return get_safe_typed('float|int', $this->source, 'max');
    }


    /**
     * Set the maximum value for number input elements
     *
     * @param float|int|null $value
     * @param bool           $equal
     *
     * @return static
     */
    public function setMax(float|int|null $value, bool $equal = true): static
    {
        $this->ensureInputType(EnumInputType::number);
        $this->validateNumberTypeInput('max', $value);

        $this->addValidationFunction(function (ValidatorInterface $_validator) use ($value, $equal) {
            $_validator->isLessThan($value, $equal);
        }, 'max');

        return $this->setKey($value, 'max');
    }


    /**
     * Returns the minimum_date object for date input elements
     *
     * @param DateTimeZone|string|null $timezone
     *
     * @return PhoDateTimeInterface|null
     */
    public function getMinimumDateObject(DateTimeZone|string|null $timezone = null): PhoDateTimeInterface|null
    {
        return get_safe_typed(PhoDateTimeInterface::class, $this->source, 'minimum_date');
    }


    /**
     * Set the minimum_date object for date input elements
     *
     * @param PhoDateTimeInterface|null $value
     * @param bool                      $equal
     *
     * @return static
     */
    public function setMinimumDateObject(PhoDateTimeInterface|null $value, bool $equal = false): static
    {
        $this->ensureInputType(EnumInputType::date);

        $this->addValidationFunction(function (ValidatorInterface $_validator) use ($value, $equal) {
            $_validator->isAfter($value, $equal);
        }, 'minimum_date');

        return $this->setKey($value, 'minimum_date');
    }


    /**
     * Returns the maximum_date object for date input elements
     *
     * @param DateTimeZone|string|null $timezone
     *
     * @return PhoDateTimeInterface|null
     */
    public function getMaximumDateObject(DateTimeZone|string|null $timezone = null): PhoDateTimeInterface|null
    {
        return get_safe_typed(PhoDateTimeInterface::class, $this->source, 'maximum_date');
    }


    /**
     * Set the maximum_date object for date input elements
     *
     * @param PhoDateTimeInterface|null $value
     * @param bool                      $equal
     *
     * @return static
     */
    public function setMaximumDateObject(PhoDateTimeInterface|null $value, bool $equal = false): static
    {
        $this->ensureInputType(EnumInputType::date);

        $this->addValidationFunction(function (ValidatorInterface $_validator) use ($value, $equal) {
            $_validator->isBefore($value, $equal);
        }, 'maximum_date');

        return $this->setKey($value, 'maximum_date');
    }


    /**
     * Ensures that the current column uses a number type input element
     *
     * @note This method considers number the following input types: number, range, date, datetime-local, time, week,
     *       month
     *
     * @param string           $key
     * @param string|float|int $value
     *
     * @return void
     */
    protected function validateNumberTypeInput(string $key, string|float|int $value): void
    {
        if (is_callable(isset_get($this->source['element']))) {
            // We cannot validate data types for this since it is a callback function
            return;
        }

        if (isset_get($this->source['element'], EnumElement::input) !== EnumElement::input) {
            throw new OutOfBoundsException(tr('Cannot set attribute ":attribute" with value ":value" for column ":column", it is an ":element" element, attribute ":attribute" can only be used for "number" type input elements', [
                ':attribute' => $key,
                ':column'    => $this->getColumn(),
                ':element'   => $this->source['element']->value,
                ':value'     => $value,
            ]));
        }

        switch (isset_get($this->source['type'], 'text')) {
            case 'number':
                // no break
            case 'range':
                // no break
            case 'date':
                // no break
            case 'datetime-local':
                // no break
            case 'month':
                // no break
            case 'week':
                // no break
            case 'time':
                break;

            default:
                throw new OutOfBoundsException(tr('Cannot set :attribute ":value" for column ":column", it is an ":type" type input element, :attribute can only be used for "number" type input elements', [
                    ':attribute' => $key,
                    ':column'    => $this->getColumn(),
                    ':type'      => $this->source['type'] ?? 'text',
                    ':value'     => $value,
                ]));
        }
    }


    /**
     * Returns the minlength for this textarea or text input column
     *
     * @return int|null
     */
    public function getMinLength(): ?int
    {
        return get_safe_typed('int', $this->source, 'minlength');
    }


    /**
     * Sets the minlength for this textarea or text input column
     *
     * @param int|null $value
     *
     * @return static
     */
    public function setMinLength(?int $value): static
    {
        $this->ensureInputType(EnumInputType::text)
             ->validateTextTypeElement('minlength', $value)
             ->addValidationFunction(function (ValidatorInterface $_validator) use ($value) {
                 $_validator->hasMinCharacters($value);
             }, 'minlength');

        return $this->setKey($value, 'minlength');
    }


    /**
     * Returns the maxlength for this textarea or text ibput column
     *
     * @return int|null
     */
    public function getMaxLength(): ?int
    {
        return get_safe_typed('int', $this->source, 'maxlength');
    }


    /**
     * Sets the maxlength for this textarea or text input column
     *
     * @param int|null $value
     *
     * @return static
     */
    public function setMaxLength(?int $value): static
    {
        $this->ensureInputType(EnumInputType::text)
             ->addValidationFunction(function (ValidatorInterface $_validator) use ($value) {
                 $_validator->hasMaxCharacters($value);
             }, 'maxlength');

        return $this->setKey($value, 'maxlength');
    }


    /**
     * Returns if the entry is hidden (and will be rendered as a hidden element)
     *
     * @note Defaults to false
     * @return bool|null
     */
    public function getHidden(): ?bool
    {
        return get_safe_typed('bool', $this->source, 'hidden', false);
    }


    /**
     * Sets if the entry is hidden (and will be rendered as a hidden element)
     *
     * @note Defaults to false
     *
     * @param bool|null $value
     *
     * @return static
     */
    public function setHidden(?bool $value): static
    {
        // Hidden objects have no size
        if ($value) {
            $this->setSize(null);
        }

        return $this->setKey((bool) $value, 'hidden');
    }


    /**
     * If true, will enable browser auto-complete for this input control
     *
     * @return bool
     */
    public function getAutoComplete(): bool
    {
        return get_safe_typed('bool', $this->source, 'autocomplete', false);
    }


    /**
     * If true, will enable browser auto-complete for this input control
     *
     * @param array|bool|null $value
     *
     * @return static
     */
    public function setAutoComplete(bool|null $value): static
    {
        return $this->setKey($value, 'autocomplete');
    }


    /**
     * Returns the cli auto-completion queries for this column
     *
     * @return callable|array|bool|null
     */
    public function getCliAutoComplete(): callable|array|bool|null
    {
        return get_safe_typed('array|bool', $this->source, 'cli_auto_complete');
    }


    /**
     * If true, will enable browser auto-suggest for this input control
     *
     * @note Defaults to false
     * @return bool
     */
    public function getAutoSuggest(): bool
    {
        return get_safe_typed('bool', $this->source, 'autosuggest', true);
    }


    /**
     * If true, will enable browser auto-suggest for this input control
     *
     * @note Defaults to false
     *
     * @param bool|null $value
     *
     * @return static
     */
    public function setAutoSuggest(?bool $value): static
    {
        return $this->setKey((bool) $value, 'autosuggest');
    }


    /**
     * The label to be shown on HTML clients
     *
     * @return string|null
     */
    public function getLabel(): ?string
    {
        return get_safe_typed('string', $this->source, 'label');
    }


    /**
     * Returns true if this Definition has a label specified
     *
     * @return bool $value
     */
    public function hasLabel(): bool
    {
        return (bool) get_safe_typed('string', $this->source, 'label');
    }


    /**
     * The label to be shown on HTML clients
     *
     * @param string|null $value
     *
     * @return static
     */
    public function setLabel(?string $value): static
    {
        return $this->setKey($value, 'label');
    }


    /**
     * Returns the boilerplate col size for this column, must be integer number between 1 and 12
     *
     * @return int|null
     */
    public function getSize(): ?int
    {
        return get_safe_typed('int', $this->source, 'size', 12);
    }


    /**
     * Sets the boilerplate col size for this column, must be integer number between 1 and 12
     *
     * @param int|null $value
     *
     * @return static
     */
    public function setSize(?int $value): static
    {
        if ($value !== null) {
            if (($value < 1) or ($value > 12)) {
                throw new OutOfBoundsException(tr('Invalid size ":value" specified for column ":column", it must be an integer number between 1 and 12', [
                    ':column' => $this->getColumn(),
                    ':value'  => $value,
                ]));
            }
        }

        return $this->setKey($value, 'size');
    }


    /**
     * Returns if changes to the field result into an auto-submit
     *
     * @return ScriptInterface|bool
     */
    public function getAutoSubmit(): ScriptInterface|bool
    {
        return get_safe_typed(ScriptInterface::class . '|bool', $this->source, 'auto_submit', false);
    }


    /**
     * Returns if changes to the field result into an auto-submit
     *
     * @param ScriptInterface|bool|null $value
     *
     * @return static
     */
    public function setAutoSubmit(ScriptInterface|bool|null $value): static
    {
        if (!$value) {
            $value = (bool) $value;
        }

        return $this->setKey($value, 'auto_submit');
    }


    /**
     * Returns a data source for the HTML client element contents of this column
     *
     * The data source may be specified as a query string or a key => value array
     *
     * @return array|PDOStatement|Stringable|string|null
     */
    public function getSource(): array|PDOStatement|Stringable|string|null
    {
        return get_safe_typed('array|PDOStatement|Stringable|string|null', $this->source, 'source');
    }


    /**
     * Sets a data source for the HTML client element contents of this column
     *
     * The data source may be specified as a query string or a key => value array
     *
     * @param array|PDOStatement|Stringable|string|null $source
     * @param bool                                      $strict
     *
     * @return static
     */
    public function setSource(array|PDOStatement|Stringable|string|null $source, bool $strict = false): static
    {
        $this->setKey($source, 'source');

        if ($source) {
            if ($source instanceof SqlQueryInterface) {
                $source = sql()->query($source);

            }

            if ($source instanceof PDOStatement) {
                $source = $source->fetchAll();
            }

            if (is_array($source)) {
                // The submitted user data value must be in the definition source
                $this->addValidationFunction(function (ValidatorInterface $_validator) use ($source, $strict) {
                    $_validator->isInArray(array_keys($source), $strict);
                }, 'source');
            }
        }

        return $this;
    }


    /**
     * Returns a transform source for the HTML client element contents of this column
     *
     * The transform source may be specified as a query string or a key => value array
     *
     * @return PDOStatement|Stringable|array|string|null
     */
    public function getTransform(): PDOStatement|Stringable|array|string|null
    {
        return get_safe_typed('array|PDOStatement|Stringable|string|null', $this->source, 'transform');
    }


    /**
     * Sets a transform source for the HTML client element contents of this column
     *
     * The transform source may be specified as a query string or a key => value array
     *
     * @param PDOStatement|Stringable|array|string|null $source
     *
     * @return static
     */
    public function setTransform(PDOStatement|Stringable|array|string|null $source): static
    {
        $this->setKey($source, 'transform');

        if ($source) {
            if ($source instanceof SqlQueryInterface) {
                $source = sql()->query($source);

            }

            if ($source instanceof PDOStatement) {
                $source = $source->fetchAll();
            }

            if (is_array($source)) {
                // The submitted user transform value must be in the definition source
                $this->addValidationFunction(function (ValidatorInterface $_validator) use ($source) {
                    $_validator->isInArray(array_keys($source))->sanitizeSearchReplace($source);
                }, 'transform');
            }
        }

        return $this;
    }


    /**
     * Returns variables for the component
     *
     * Format should be like
     *
     * [
     *     'countries_id' => '$("#countries_id").val()',
     *     'states_id'    => '$("#states_id").val()'
     * ]
     *
     * @return array|null
     */
    public function getVariables(): array|null
    {
        return get_safe_typed('array', $this->source, 'variables');
    }


    /**
     * Sets variables for the component
     *
     * Format should be like
     *
     * [
     *     'countries_id' => '$("#countries_id").val()',
     *     'states_id'    => '$("#states_id").val()'
     * ]
     *
     * @param array|null $value
     *
     * @return static
     */
    public function setVariables(array|null $value): static
    {
        return $this->setKey($value, 'variables');
    }


    /**
     * Returns a query execute bound variables execute array for the specified query string source
     *
     * @note Requires "source" to be a query string
     * @return array|null
     */
    public function getExecute(): ?array
    {
        return get_safe_typed('array', $this->source, 'execute');
    }


    /**
     * Sets a query execute bound variables execute array for the specified query string source
     *
     * @note Requires "source" to be a query string
     *
     * @param array|string|null $value
     *
     * @return static
     */
    public function setExecute(array|string|null $value): static
    {
        if (!array_key_exists('source', $this->source)) {
            throw new OutOfBoundsException(tr('Cannot specify execute array ":value" for column ":column", a data query string source must be specified first', [
                ':column' => $this->getColumn(),
                ':value'  => $value,
            ]));
        }
        if (is_array($this->source['source'])) {
            throw new OutOfBoundsException(tr('Cannot specify execute array ":value" for column ":column", the "source" must be a string query but is an array instead', [
                ':column' => $this->getColumn(),
                ':value'  => $value,
            ]));
        }

        return $this->setKey($value, 'execute');
    }


    /**
     * Sets the cli auto-completion queries for this column
     *
     * @param callable|array|bool|null $value
     *
     * @return static
     */
    public function setCliAutoComplete(callable|array|bool|null $value): static
    {
        if ($value === false) {
            throw new OutOfBoundsException(tr('Invalid value "FALSE" specified for column ":column", it must be "TRUE" or an array with only the keys "word" and "noword"', [
                ':column' => $this->getColumn(),
            ]));
        }

        if (is_array($value)) {
            if (count($value) !== 2) {
                $fail = true;
            }

            if (!array_key_exists('word', $value) or !array_key_exists('noword', $value)) {
                $fail = true;
            }

            if (isset($fail)) {
                throw new OutOfBoundsException(tr('Invalid value ":value" specified for column ":column", it must be "TRUE" or an array with only the keys "word" and "noword"', [
                    ':column' => $this->getColumn(),
                    ':value'  => $value,
                ]));
            }
        }

        return $this->setKey($value, 'cli_auto_complete');
    }


    /**
     * Sets the alternative CLI column names for this column
     *
     * @param string|null $value
     *
     * @return static
     */
    public function setCliColumn(?string $value): static
    {
        return $this->setKey($value, 'cli_column');
    }


    /**
     * Returns the render_html_required_attribute_for_new flag for this column
     *
     * @return bool
     */
    public function getRenderHtmlRequiredAttributeForNew(): bool
    {
        return get_safe_typed('bool', $this->source, 'render_html_required_attribute_for_new', true);
    }


    /**
     * Sets the render_html_required_attribute_for_new flag for this column
     *
     * @param bool|null $value
     *
     * @return static
     */
    public function setRenderHtmlRequiredAttributeForNew(?bool $value): static
    {
        return $this->setKey($value ?? true, 'render_html_required_attribute_for_new');
    }


    /**
     * Returns if this column is required or not
     *
     * @note Is the exact opposite of Definition::getOptional()
     * @note Defaults to true
     *
     * @param bool $get_real_value
     *
     * @return bool
     */
    public function getRequired(bool $get_real_value = true): bool
    {
        return !$this->getOptional($get_real_value);
    }


    /**
     * Returns if this column is optional or not
     *
     * @note Defaults to false
     *
     * @note If the column is not optional (so it is required) and the render_html_required_attribute_for_new flag is set in this
     *       Definition, it may still be set to optional if a couple of criteria is met:
     *          - the column is required
     *          - the object in the column is new
     *          - the flag for "get_render_html_required_attribute_for_new" is false
     *       If all of these criteria are met, this method will return true, or just if the column  is not required to
     *       begin with.
     *
     * @param bool $get_real_value
     *
     * @return bool
     */
    public function getOptional(bool $get_real_value = true): bool
    {
        $return = get_safe_typed('bool', $this->source, 'optional', false);

        if ($return) {
            return true;
        }

        if ($get_real_value) {
            return false;
        }

        if ($this->getRenderHtmlRequiredAttributeForNew() === false) {
            if ($this->getDataEntryObject()->isNew()) {
                return true;
            }
        }

        return false;
    }


    /**
     * Sets if this column is optional or not
     *
     * @note Defaults to false
     *
     * @param bool|null $value
     * @param mixed     $default
     *
     * @return static
     */
    public function setOptional(?bool $value, mixed $default = null): static
    {
        if (!$value and $default) {
            // If not optional, we cannot have a default value
            throw new OutOfBoundsException(tr('Cannot assign default value ":value" when the definition is not optional', [
                ':value' => $default,
            ]));
        }

        $this->setKey($default, 'default');
        $this->setKey((bool) $value, 'optional');

        return $this;
    }


    /**
     * Returns the placeholder for this column
     *
     * @return string|null
     */
    public function getPlaceholder(): ?string
    {
        return get_safe_typed('string', $this->source, 'placeholder');
    }


    /**
     * Sets the placeholder for this column
     *
     * @param string|null $value
     *
     * @return static
     */
    public function setPlaceholder(?string $value): static
    {
        $this->validateTextTypeElement('placeholder', $value);

        return $this->setKey($value, 'placeholder');
    }


    /**
     * Returns the input_mask for this column
     *
     * @return string|null
     */
    public function getInputMask(): ?string
    {
        return get_safe_typed('string', $this->source, 'input_mask');
    }


    /**
     * Sets the input_mask for this column
     *
     * @param string|null $value
     *
     * @return static
     */
    public function setInputMask(?string $value): static
    {
        $this->validateTextTypeElement('input_mask', $value);
        return $this->setKey($value, 'input_mask');
    }


    /**
     * Ensures that the current column uses a text type input element or textarea element
     *
     * @param string                $key
     * @param string|float|int|null $value
     *
     * @return static
     */
    protected function validateTextTypeElement(string $key, string|float|int|null $value): static
    {
        if (is_callable(isset_get($this->source['element']))) {
            // We cannot validate data types for this since it is a callback function
            return $this;
        }

        switch (isset_get($this->source['element'])) {
            case EnumElement::textarea:
                // no break

            case EnumElement::select:
                // no break

            case EnumElement::div:
                // no break

            case EnumElement::span:
                // no break

            case EnumElement::tooltip: // This is a pseudo-element
                break;

            case null:
                // This is the default, so "input"

            case EnumElement::input:
                if (!array_key_exists('type', $this->source) or in_array($this->source['type'], ['text', 'email', 'url', 'password'])) {
                    break;
                }

                throw new OutOfBoundsException(tr('Cannot set attribute ":attribute" with value ":value" for column ":column", it is an ":type" type input element, and attribute ":attribute" can only be used for textarea elements or input elements with "text" type', [
                    ':attribute' => $key,
                    ':column'    => $this->getColumn(),
                    ':type'      => $this->source['type'] ?? 'text',
                    ':value'     => $value,
                ]));

            default:
                throw new OutOfBoundsException(tr('Cannot set attribute ":attribute" with value ":value" for column ":column", it is an ":element" element, and attribute ":attribute" can only be used for textarea elements or input elements with "text" type', [
                    ':attribute' => $key,
                    ':column'    => $this->getColumn(),
                    ':element'   => $this->source['element']->value,
                    ':value'     => $value,
                ]));
        }

        return $this;
    }


    /**
     * Returns the display_callback for this column
     *
     * @return callable|null
     */
    public function getDisplayCallback(): ?callable
    {
        return get_safe_typed('object|callable', $this->source, 'display_callback');
    }


    /**
     * Sets the display_callback for this column
     *
     * @param callable|null $value
     *
     * @return static
     */
    public function setDisplayCallback(?callable $value): static
    {
        return $this->setKey($value, 'display_callback');
    }


    /**
     * Returns the pattern for this textarea or text input column
     *
     * @return string|null
     */
    public function getPattern(): ?string
    {
        return get_safe_typed('string', $this->source, 'pattern');
    }


    /**
     * Sets the pattern for this textarea or text input column
     *
     * @param string|null $value
     *
     * @return static
     */
    public function setPattern(?string $value): static
    {
        $this->validateTextTypeElement('pattern', $value);

        return $this->setKey($value, 'pattern');
    }


    /**
     * Returns the tooltip for this column
     *
     * @return string|null
     */
    public function getTooltip(): ?string
    {
        return get_safe_typed('string', $this->source, 'tooltip');
    }


    /**
     * Return the step value for number input elements
     *
     * @return string|float|int|null
     */
    public function getStep(): string|float|int|null
    {
        return get_safe_typed('string|float|int', $this->source, 'step');
    }


    /**
     * Set the step value for number input elements
     *
     * @param string|float|int|null $value
     *
     * @return static
     */
    public function setStep(string|float|int|null $value): static
    {
        $this->ensureInputType(EnumInputType::number);
        $this->validateNumberTypeInput('step', $value);

        return $this->setKey($value, 'step');
    }


    /**
     * Returns the rows value for textarea elements
     *
     * @return int|null
     */
    public function getRows(): int|null
    {
        return get_safe_typed('int', $this->source, 'rows');
    }


    /**
     * Sets the rows value for textarea elements
     *
     * @param int|null $value
     *
     * @return static
     */
    public function setRows(?int $value): static
    {
        $this->ensureElement(EnumElement::textarea);

        if (array_get_safe($this->source, 'element') !== EnumElement::textarea) {
            throw new OutOfBoundsException(tr('Cannot define rows for column ":column", the element is a ":element" but should be a "textarea', [
                ':column'  => $this->getColumn(),
                ':element' => $this->source['element']->value,
            ]));
        }

        return $this->setKey($value, 'rows');
    }


    /**
     * Returns the default value for this column
     *
     * @return mixed
     */
    public function getDefault(): mixed
    {
        $return = array_get_safe($this->source, 'default');

        if (is_callable($return)) {
            $return = $return();
        }

        return $return;
    }


    /**
     * Sets the default value for this column
     *
     * @param mixed $value
     *
     * @return static
     */
    public function setDefault(mixed $value): static
    {
        return $this->setKey($value, 'default');
    }


    /**
     * Returns the initial default value for this column
     *
     * @return mixed
     */
    public function getInitialDefault(): mixed
    {
        $return = array_get_safe($this->source, 'initial_default');

        if (is_callable($return)) {
            $return = $return();
        }

        return $return;
    }


    /**
     * Sets the initial default value for this column
     *
     * @param mixed $value
     *
     * @return static
     */
    public function setInitialDefault(mixed $value): static
    {
        return $this->setKey($value, 'initial_default');
    }


    /**
     * Returns the default value for this column if the value is NULL
     *
     * @return string|float|int|bool|null
     */
    public function getNullDefault(): string|float|int|bool|null
    {
        return get_safe_typed('string|float|int|bool|null', $this->source, 'null_default');
    }


    /**
     * Sets the default value for this column if the value is NULL
     *
     * @note Defaults to false
     *
     * @param string|float|int|bool|null $value
     *
     * @return static
     */
    public function setNullDefault(string|float|int|bool|null $value = null): static
    {
        return $this->setKey($value, 'null_default');
    }


    /**
     * Returns the value that will be displayed when the real value is NULL
     *
     * @return string|float|int|bool|null
     */
    public function getNullDisplay(): string|float|int|bool|null
    {
        return get_safe_typed('string|float|int|bool|null', $this->source, 'null_display');
    }


    /**
     * Sets the value that will be displayed when the real value is NULL
     *
     * @note Defaults to false
     *
     * @param string|float|int|bool|null $value
     *
     * @return static
     */
    public function setNullDisplay(string|float|int|bool|null $value = null): static
    {
        return $this->setKey($value, 'null_display');
    }


    /**
     * Returns if this column should be stored with NULL in the database if empty
     *
     * @return bool
     */
    public function getForceNull(): bool
    {
        return (bool) get_safe_typed('bool', $this->source, 'force_null', false);
    }


    /**
     * Sets if this column should be stored with NULL in the database if empty
     *
     * @note Defaults to false
     *
     * @param bool $value
     *
     * @return static
     */
    public function setForceNull(bool $value): static
    {
        return $this->setKey($value, 'force_null');
    }


    /**
     * Returns what element should be displayed if the value of this entry is NULL
     *
     * @return EnumElement|null
     */
    public function getNullElement(): EnumElement|null
    {
        return get_safe_typed(EnumElement::class, $this->source, 'null_element');
    }


    /**
     * Sets what element should be displayed if the value of this entry is NULL
     *
     * @param EnumElement|null $value
     *
     * @return static
     */
    public function setNullElement(EnumElement|null $value): static
    {
        return $this->setKey($value, 'null_element');
    }


    /**
     * Returns if this column should be disabled if the value is NULL
     *
     * @note Defaults to false
     * @return bool
     */
    public function getNullDisabled(): bool
    {
        return get_safe_typed('bool', $this->source, 'null_disabled', false);
    }


    /**
     * Sets if this column should be disabled if the value is NULL
     *
     * @note Defaults to false
     *
     * @param bool|null $value
     *
     * @return static
     */
    public function setNullDisabled(?bool $value): static
    {
        return $this->setKey((bool) $value, 'null_disabled');
    }


    /**
     * Returns if this column should be readonly if the value is NULL
     *
     * @note Defaults to false
     * @return bool
     */
    public function getNullReadonly(): bool
    {
        return get_safe_typed('bool', $this->source, 'null_readonly', false);
    }


    /**
     * Sets if this column should be readonly if the value is NULL
     *
     * @note Defaults to false
     *
     * @param bool|null $value
     *
     * @return static
     */
    public function setNullReadonly(?bool $value): static
    {
        return $this->setKey((bool) $value, 'null_readonly');
    }


    /**
     * Returns the type for this element if the value is NULL
     *
     * @return string|null
     */
    public function getNullInputType(): ?string
    {
        return get_safe_typed('string', $this->source, 'null_type');
    }


    /**
     * Sets the type for this element if the value is NULL
     *
     * @param EnumInputType|null $value
     *
     * @return static
     */
    public function setDbNullInputType(?EnumInputType $value): static
    {
        return $this->setNullElement(EnumElement::input)
                    ->setKey($value->value, 'null_type');
    }


    /**
     * Returns the type for this element if the value is NULL
     *
     * @return array|null
     */
    public function getValidationFunctions(): ?array
    {
        return get_safe_typed('array', $this->source, 'validation_functions');
    }


    /**
     * Returns the help text for this column
     *
     * @return string|null
     */
    public function getHelpText(): ?string
    {
        return get_safe_typed('string', $this->source, 'help_text');
    }


    /**
     * Sets the help text for this column
     *
     * @param string|null $value
     *
     * @return static
     */
    public function setHelpText(?string $value): static
    {
        $this->setKey(trim($value), 'help_text');
        if (!$this->getKey('tooltip')) {
            // Default tooltip to help text
            return $this->setTooltip($value);
        }

        return $this;
    }


    /**
     * Sets  the tooltip for this column
     *
     * @param string|null $value
     *
     * @return static
     */
    public function setTooltip(?string $value): static
    {
        return $this->setKey($value, 'tooltip');
    }


    /**
     * Returns the help text group for this column
     *
     * @return string|null
     */
    public function getHelpGroup(): ?string
    {
        return get_safe_typed('string', $this->source, 'help_group');
    }


    /**
     * Sets the help text group for this column
     *
     * @param string|null $value
     *
     * @return static
     */
    public function setHelpGroup(?string $value): static
    {
        return $this->setKey($value, 'help_group');
    }


    /**
     * Validate this column according to the column definitions
     *
     * @param ValidatorInterface $_validator
     *
     * @return bool
     */
    public function validate(ValidatorInterface $_validator): bool
    {
        if ($this->isMeta()) {
            // This column is metadata and should not be modified or validated, plain ignore it.
            return false;
        }

        // Get column and ensure checkbox inputs always are boolean
        $column = $this->validateGetColumn($_validator);
        $bool   = ($this->getInputType()?->value === 'checkbox');

        if (!$column) {
            return false;
        }

        // Select the column to validate
        $_validator->select($column, !$bool);

        if (!$this->getRender()) {
            if (!$this->getForceValidations()) {
                // This column renders so we are fine validating it
                $_validator->doNotValidate();
                return false;
            }
        }

        // Process empty values
        $this->validateProcessEmptyValues($_validator, $column);

        if ($this->_data_entry?->isApplying()) {
            // If we are applying to a DataEntry, READONLY, DISABLED, and NORENDER columns are treated differently
            if ($this->validateProcessAppliedReadonlyDisabled($_validator, $column)) {
                // Yeah, this column is readonly / disabled and should not be validated (and not saved either)
                return false;
            }

            if ($this->validateProcessAppliedNotRendering($_validator, $column)) {
                // This column does not render so should not be validated (and not saved either)
                return false;
            }

        } else {
            // Does this column require a static value?
            $this->validateProcessStaticValue($_validator, $column);
        }

        if ($this->validateProcessNoValidationOrDefaults($_validator, $column)) {
            // Apply all validations
            foreach ($this->_validations as $_validation) {
                $_validation($_validator);
            }
        }

        return true;
    }


    /**
     * Returns the column that should be validated
     *
     * @note This method will return NULL if the column name is empty, which means that this column should NOT be
     *       validated nor used
     *
     * @param ValidatorInterface $_validator The validator that will validate all values
     *
     * @return string|null                  The column name that should be validated
     */
    protected function validateGetColumn(ValidatorInterface $_validator): ?string
    {
        if ($_validator instanceof ArgvValidatorInterface) {
            // These are arguments directly from the command line, we need to interpret the keys using CLI definitions
            $column =  $this->getCliColumn();

            if (!$column) {
                // This column name is empty. Coming from static::getCliColumn() this means that this column should NOT
                // be validated nor used
                return null;
            }

            // Column name prefix is an HTML form array prefix? Then close the array
            if (str_ends_with((string) $_validator->getPrefix(), '[')) {
                $column .= ']';
            }

            return $column;
        }

        // These arguments are either from GetValidator, PostValidator, or the ArrayValidator.
        // Use standard column name
        return $this->getColumn();
    }


    /**
     * Processes values that are empty, before continuing validation
     *
     * This method will process the current colum if its empty:
     *   If the value is considered empty and this definition has force_null set, the empty will be converted to NULL.
     *
     *   If the value is NULL, and this definition has null_default set, the value will be updated to whatever
     *   null_default is
     *
     * @param ValidatorInterface $_validator The validator containing all validations for all columns
     * @param string             $column    The column being processed
     *
     * @return void
     */
    protected function validateProcessEmptyValues(ValidatorInterface $_validator, string $column): void
    {
        if (!$_validator->get($column)) {
            // If this column is empty, should it be NULL?
            if ($this->getForceNull()) {
                $_validator->set(null, $column);
            }

            // If this column is NULL, should it have a default value?
            if ($_validator->get($column) === null) {
                $_validator->set($this->getNullDefault(), $column);
            }
        }
    }


    /**
     * Checks if this column is readonly and/or disabled
     *
     * @param ValidatorInterface $_validator The validator containing all validations for all columns
     * @param string             $column    The column being processed
     *
     * @return bool                         True if this column is readonly or disabled and should not be validated
     */
    protected function validateProcessAppliedReadonlyDisabled(ValidatorInterface $_validator, string $column): bool
    {
        // If we are applying to a DataEntry, READONLY, DISABLED, and NORENDER columns are treated differently
        if ($this->getReadonly() or $this->getDisabled()) {
            // This column CAN be submitted, but will not be modified, so validation is not required
            // This behavior changes if a static value was specified, though, check that here.
            // Yeah, this is your standard "readonly / disabled" column. Do not validate it.
            $this->validateProcessStaticValue($_validator, $column);
            $_validator->doNotValidate();
            return true;
        }

        return false;
    }


    /**
     * Process not rendering columns
     *
     * @param ValidatorInterface $_validator The validator containing all validations for all columns
     * @param string             $column    The column being processed
     *
     * @return bool                         True if this column does NOT render, false when it renders
     */
    protected function validateProcessAppliedNotRendering(ValidatorInterface $_validator, string $column): bool
    {
        if ($this->getRender()) {
            // This column renders so we are fine validating it
            return false;
        }

        // This column  is not rendered (so not sent to the user) which means that it CANNOT be submitted.
        // If the user submitted it, they are messing around, do not allow it!
        if ($_validator->get($column)) {
            // This column  is not rendered and should not have a value whilst applying unless forced processing.
            if (!$this->getForceValidations()) {
                // Frack...
                Incident::new()
                        ->setSeverity(EnumSeverity::high)
                        ->setType('Non rendered data submitted')
                        ->setTitle(tr('User submitted column ":column" which was not rendered and MAY NOT be specified', [
                            ':column' => $column
                        ]))
                        ->setDetails([
                            'column' => $column,
                            'data'   => $_validator->getSource()
                        ])
                        ->setNotifyRoles('security')
                        ->save();

                $_validator->addSoftFailure(tr('The field ":field" is unknown', [':field' => $column]));
            }
        }

        // Do not validate this column and try to apply static value
        $this->validateProcessStaticValue($_validator, $column);
        $_validator->doNotValidate();
        return true;
    }


    /**
     * Applies no-validation or default values
     *
     * @param ValidatorInterface $_validator The validator containing all validations for all columns
     * @param string             $column    The column being processed
     *
     * @return bool
     */
    protected function validateProcessNoValidationOrDefaults(ValidatorInterface $_validator, string $column): bool
    {
        if ($this->getNoValidation() or $this->getIgnored()) {
            // Do not perform validations, or ignore the column completely
            $_validator->doNotValidate();

            Log::warning(ts('Not validating DataEntry object ":object" column ":column" because it has one of the "no_validation" or "ignored" flag set', [
                ':column' => $column,
                ':object' => $this->getDataEntryObject() ? get_class($this->getDataEntryObject()) : '-',
            ]), 3);

            return false;

        }

        // Apply default validations
        if ($this->getOptional()) {
            $_validator->isOptional($this->getDefault());
        }

        if ($this->getUnique()) {
            $_validator->isUnique();
        }

        return true;
    }


    /**
     * Attempts to set a static value from this definition for this column, returns true if a static value was set,
     * false otherwise
     *
     * @note If the defined static value for this function is callable (in other words, a closure) it will be executed
     *       and the return value will be assigned as the value for this column
     *
     * @param ValidatorInterface $_validator The ValidatorInterface object that contains the values for this definition
     * @param string             $column    The column to process
     *
     * @return bool                         True if a static value was set, false otherwise
     */
    protected function validateProcessStaticValue(ValidatorInterface $_validator, string $column): bool
    {
        if ($this->getValue()) {
            // For buttons, value is the button label, NOT THE DEFAULT VALUE!
             switch ($this->getInputType()) {
                 case EnumInputType::submit:
                     // no break

                 case EnumInputType::button:
                     // no break

                 case EnumInputType::reset:
                     // no break

                 case EnumInputType::create_button:
                     // no break

                 case EnumInputType::audit_button:
                     // no break

                 case EnumInputType::delete_button:
                     // no break

                 case EnumInputType::undelete_button:
                     // no break

                 case EnumInputType::lock_button:
                     // no break

                 case EnumInputType::unlock_button:
                    return false;
            }

            // This column has a static value, force the value
            $value  = $this->getValue();
            $prefix = $_validator->getPrefix();

            if (is_callable($value)) {
                $value = $value($_validator->getSource(), $prefix);
            }

            $_validator->set($value, $prefix . $column)->doNotValidate();
            return true;
        }

        return false;
    }


    /**
     * Return if this column is a meta column
     *
     * If this column is a meta column, it will be readonly for user actions
     *
     * @note Defaults to false
     *
     * @return bool
     *
     * @see  Definition::getRender()
     *
     */
    public function isMeta(): bool
    {
        return in_array($this->getColumn(), static::getMetaColumns());
    }


    /**
     * Returns the default meta data for DataEntry object
     *
     * @return array
     */
    final public function getMetaColumns(): array
    {
        if ($this->_data_entry) {
            // Return the meta-columns from the data entry
            return $this->_data_entry->getMetaColumns();
        }

        // There is no data entry specified, we do not know anything about meta columns!
        return [];
    }


    /**
     * Returns if the value cannot be modified and this element will be shown as disabled on HTML clients
     *
     * @note Defaults to false
     * @return bool|null
     */
    public function getReadonly(): ?bool
    {
        return in_array($this->getColumn(), static::getMetaColumns()) or get_safe_typed('bool', $this->source, 'readonly', false);
    }


    /**
     * If true, the value cannot be modified and this element will be shown as disabled on HTML clients
     *
     * @note Defaults to false
     *
     * @param bool|null         $readonly
     * @param bool|null         $set_disabled
     * @param string|false|null $title
     *
     * @return static
     */
    public function setReadonly(?bool $readonly, ?bool $set_disabled = null, string|false|null $title = null): static
    {
        if ($set_disabled) {
            $this->setDisabled($readonly, false);
        }

        return $this->setKey((bool) $readonly, 'readonly')
                    ->setTooltip($title);
    }


    /**
     * Returns if the value cannot be modified and this element will be shown as disabled on HTML clients
     *
     * @note Defaults to false
     * @return bool|null
     */
    public function getDisabled(): ?bool
    {
        return in_array($this->getColumn(), static::getMetaColumns()) or get_safe_typed('bool', $this->source, 'disabled', false);
    }


    /**
     * If true, the value cannot be modified and this element will be shown as disabled on HTML clients
     *
     * @note Defaults to false
     *
     * @param bool|null         $disabled
     * @param bool|null         $set_readonly
     * @param string|false|null $title
     *
     * @return static
     */
    public function setDisabled(?bool $disabled, ?bool $set_readonly = null, string|false|null $title = null): static
    {
        if ($set_readonly) {
            $this->setReadonly($disabled, false);
        }

        return $this->setKey($disabled, 'disabled')
                    ->setTooltip($title);
    }


    /**
     * Returns if the contents of the element should be selectable by a user, or not
     *
     * @note Defaults to false
     * @return bool|null
     */
    public function getSelectable(): ?bool
    {
        return get_safe_typed('bool', $this->source, 'selectable', true);
    }


    /**
     * Sets if the contents of the element should be selectable by a user, or not
     *
     * @note Defaults to false
     *
     * @param bool|null $value
     *
     * @return static
     */
    public function setSelectable(?bool $value): static
    {
        return $this->setKey((bool) $value, 'selectable');
    }


    /**
     * Returns the static value for this column
     *
     * @return callable|string|float|int|bool|null
     */
    public function getValue(): callable|string|float|int|bool|null
    {
        return isset_get($this->source['value']);
    }


    /**
     * Returns the alternative CLI column names for this column
     *
     * @return string|null
     */
    public function getCliColumn(): ?string
    {
        if (PLATFORM_WEB or !$this->_data_entry->isApplying()) {
            // We are either on web, or on CLI while data is not being applied but set manually. Return the HTTP column
            return $this->getColumn();
        }

        // We are on the command line and data is being applied. We are working with data from the $argv command line
        if (empty($this->source['cli_column'])) {
            // This column cannot be modified on the command line, no definition available
            return null;
        }

        $return = get_safe_typed('string', $this->source, 'cli_column');

        if (str_starts_with($return, '[') and str_ends_with($return, ']')) {
            // Strip the []
            $return = substr($return, 1, -1);
        }

        return $return;
    }


    /**
     * Converts and returns the specified column name into a get or set method
     *
     * @param string $type
     *
     * @return string
     */
    public function getDataEntryMethodName(string $type): string
    {
        // Convert underscore to camelcase, so that for example column "seo_name" with type "set" becomes "setSeoName"
        return $type . Strings::underscoreToCamelcase($this->getColumn(), true);
    }
}
