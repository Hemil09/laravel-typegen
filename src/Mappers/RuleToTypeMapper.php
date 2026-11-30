<?php

namespace Hemilrajput\TypeGen\Mappers;

use Illuminate\Validation\Rules\Enum as EnumRule;
use Illuminate\Validation\Rules\File as FileRule;
use Illuminate\Validation\Rules\In as InRule;
use Illuminate\Validation\Rules\Password as PasswordRule;

/** @internal */
class RuleToTypeMapper
{
    /**
     * @param  array<mixed>|string  $rules  raw rule list for a single field
     * @return array{type: string, required: bool, nullable: bool, enum_class: ?string, constraints: array<string, mixed>}
     */
    public function map(array|string $rules): array
    {
        $tokens = $this->normalize($rules);
        $primitiveType = null;
        $specificType = null;
        $required = false;
        $nullable = false;
        $isArray = false;
        $enumClass = null;
        $constraints = [];

        foreach ($tokens as $token) {
            // Object rules (Enum, In, Rule::in(...), Password, File, etc.)
            if (is_object($token)) {
                if ($token instanceof PasswordRule) {
                    $primitiveType ??= 'string';
                    try {
                        $rf = new \ReflectionClass($token);
                        if ($rf->hasProperty('min')) {
                            $prop = $rf->getProperty('min');
                            $minLen = $prop->getValue($token);
                            if (is_numeric($minLen)) {
                                $constraints['min'] = (float) $minLen;
                            }
                        }
                        if ($rf->hasProperty('max')) {
                            $prop = $rf->getProperty('max');
                            $maxLen = $prop->getValue($token);
                            if (is_numeric($maxLen)) {
                                $constraints['max'] = (float) $maxLen;
                            }
                        }
                    } catch (\Throwable) {
                    }

                    continue;
                }

                if ($token instanceof EnumRule || $token instanceof InRule) {
                    $specificType ??= $this->describeObjectRule($token, $enumClass);
                } else {
                    $primitiveType ??= $this->describeObjectRule($token, $enumClass);
                }

                continue;
            }

            if (! is_string($token)) {
                continue;
            }

            [$name, $arg] = $this->parseToken($token);

            if (in_array($name, ['email', 'url', 'uuid', 'ulid', 'ip', 'ipv4', 'ipv6', 'date', 'lowercase', 'uppercase'], true)) {
                $constraints[$name] = true;
            } elseif ($name === 'integer') {
                $constraints['int'] = true;
            } elseif (in_array($name, ['min', 'max', 'length', 'size'], true) && $arg !== null && is_numeric($arg)) {
                $constraints[$name] = (float) $arg;
            } elseif ($name === 'gte' && $arg !== null && is_numeric($arg)) {
                $constraints['min'] = (float) $arg;
            } elseif ($name === 'lte' && $arg !== null && is_numeric($arg)) {
                $constraints['max'] = (float) $arg;
            } elseif (in_array($name, ['gt', 'lt'], true) && $arg !== null && is_numeric($arg)) {
                $constraints[$name] = (float) $arg;
            } elseif (in_array($name, ['between', 'digits_between'], true) && $arg !== null && str_contains($arg, ',')) {
                [$minVal, $maxVal] = array_map(trim(...), explode(',', $arg, 2));
                if (is_numeric($minVal) && is_numeric($maxVal)) {
                    $constraints['min'] = (float) $minVal;
                    $constraints['max'] = (float) $maxVal;
                }
            } elseif ($name === 'digits' && $arg !== null && is_numeric($arg)) {
                $constraints['length'] = (float) $arg;
            } elseif (in_array($name, ['starts_with', 'ends_with'], true) && $arg !== null && ! str_contains($arg, ',')) {
                $constraints[$name] = $arg;
            } elseif ($name === 'regex' && $arg !== null) {
                $constraints['regex'] = $arg;
            } elseif ($name === 'array' && $arg !== null && $arg !== '') {
                $keys = array_values(array_filter(array_map(trim(...), explode(',', $arg))));
                if ($keys !== []) {
                    $constraints['keys'] = $keys;
                }
            }

            match (true) {
                in_array($name, ['required', 'present'], true) => $required = true,
                $name === 'nullable' => $nullable = true,
                in_array($name, [
                    'sometimes',
                    'required_if',
                    'required_unless',
                    'required_with',
                    'required_with_all',
                    'required_without',
                    'required_without_all',
                    'prohibited',
                    'prohibited_if',
                    'prohibited_unless',
                    'exclude',
                    'exclude_if',
                    'exclude_unless',
                    'exclude_with',
                    'exclude_without',
                ], true) => $required = false,
                in_array($name, ['array', 'list'], true) => $isArray = true,
                in_array($name, ['string', 'email', 'url', 'uuid', 'ulid', 'ip', 'ipv4', 'ipv6', 'json', 'alpha', 'alpha_num', 'alpha_dash', 'lowercase', 'uppercase'], true) => $primitiveType ??= 'string',
                in_array($name, ['integer', 'numeric', 'decimal'], true) => $primitiveType ??= 'number',
                in_array($name, ['boolean', 'accepted', 'declined'], true) => $primitiveType ??= 'boolean',
                in_array($name, ['date', 'date_format', 'before', 'after'], true) => $primitiveType ??= 'string',
                in_array($name, ['file', 'image', 'mimes'], true) => $primitiveType ??= 'File',
                $name === 'in' && $arg => $specificType ??= $this->inToUnion($arg),
                $name === 'enum' && $arg => $this->handleEnumStringRule($arg, $specificType, $enumClass),
                default => null,
            };
        }

        $type = $specificType ?? $primitiveType ?? 'unknown';
        if ($isArray) {
            if (isset($constraints['keys'])) {
                $shape = implode('; ', array_map(fn (string $k): string => "{$k}?: unknown", $constraints['keys']));
                $type = "{ {$shape} }";
            } else {
                $type = "{$type}[]";
            }
        }

        return [
            'type' => $type,
            'required' => $required,
            'nullable' => $nullable,
            'enum_class' => $enumClass,
            'constraints' => $constraints,
        ];
    }

    protected function normalize(array|string $rules): array
    {
        if (is_string($rules)) {
            return explode('|', $rules);
        }

        return $rules;
    }

    protected function parseToken(string $token): array
    {
        if (! str_contains($token, ':')) {
            return [$token, null];
        }
        [$name, $arg] = explode(':', $token, 2);

        return [$name, $arg];
    }

    protected function inToUnion(string $arg): string
    {
        $values = array_map(
            function ($v): string {
                $v = trim($v, "\"' ");
                if (is_numeric($v)) {
                    return $v;
                }
                if ($v === 'null') {
                    return 'null';
                }

                return "'".str_replace("'", "\\'", $v)."'";
            },
            explode(',', $arg),
        );

        return implode(' | ', $values);
    }

    protected function describeObjectRule(object $rule, ?string &$enumClassRef = null): ?string
    {
        // Laravel's Enum rule exposes the enum class.
        if ($rule instanceof EnumRule) {
            // The class is protected; use a bound closure to read it safely.
            $enumClass = (fn () => $this->type)->call($rule);

            if (enum_exists($enumClass)) {
                $enumClassRef = $enumClass;

                return class_basename($enumClass);
            }
        }

        if ($rule instanceof InRule) {
            $values = $rule->__toString(); // "in:a,b,c"

            return $this->inToUnion(substr($values, 3));
        }

        if ($rule instanceof FileRule) {
            return 'File';
        }

        if ($rule instanceof PasswordRule) {
            return 'string';
        }

        return null;
    }

    protected function handleEnumStringRule(string $arg, ?string &$type, ?string &$enumClass): void
    {
        $type ??= class_basename($arg);
        $enumClass ??= $arg;
    }
}
