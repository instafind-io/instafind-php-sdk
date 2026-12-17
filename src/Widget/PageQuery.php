<?php

declare(strict_types=1);

namespace Instafind\Sdk\Widget;

/**
 * The query string of a page the Instafind widget controls, read and written
 * the way the widget does.
 *
 * The widget writes a filter with several values by repeating its name:
 * `?q=shoes&brand=Asics&brand=Nike&price=10-50`. PHP's own parsing (`$_GET`,
 * `parse_str()`, and every framework built on them) keeps only the last value
 * of a repeated name unless it ends in `[]`, so a server that renders the
 * widget's results from `$_GET` silently searches `brand=Nike` alone. Read the
 * raw query string (`$_SERVER['QUERY_STRING']`) with {@see fromString()}
 * instead, and build links to the same page (pagination, sort) with
 * {@see with()} and {@see toString()}, so the widget can read them back.
 *
 * Reading keeps every value of a name, in order, and also accepts the PHP
 * forms `brand[]=` and `brand[0]=` as the same name. Empty values and repeats
 * of a value under one name are dropped, as the widget drops them. Names and
 * values that are not valid UTF-8 are dropped.
 *
 * Immutable: every change returns a new instance.
 */
final class PageQuery
{
    /** Pairs read at most, as PHP's `max_input_vars` limits `$_GET`. */
    public const MAX_PAIRS = 1000;

    /**
     * @param array<int|string, list<string>> $params
     */
    private function __construct(private readonly array $params) {}

    /**
     * A query string as the browser sent it, with or without the leading `?`.
     */
    public static function fromString(string $queryString): self
    {
        $params = [];
        $pairs = explode('&', ltrim($queryString, '?'), self::MAX_PAIRS + 1);

        foreach (array_slice($pairs, 0, self::MAX_PAIRS) as $pair) {
            [$rawName, $rawValue] = array_pad(explode('=', $pair, 2), 2, '');
            $name = self::baseName(urldecode($rawName));
            $value = urldecode($rawValue);
            if ($name !== '' && mb_check_encoding($name, 'UTF-8') && mb_check_encoding($value, 'UTF-8')) {
                $params = self::add($params, $name, $value);
            }
        }

        return new self($params);
    }

    /**
     * Parameters given as a map, a list for a name with several values.
     *
     * @param array<string, string|int|float|list<string|int|float>> $params
     */
    public static function fromArray(array $params): self
    {
        $query = new self([]);
        foreach ($params as $name => $values) {
            $query = $query->with((string) $name, $values);
        }

        return $query;
    }

    /**
     * Every name with its values, in the order they came. A name of digits
     * only (`0=x`) is an int key, as in any PHP array.
     *
     * @return array<int|string, list<string>>
     */
    public function all(): array
    {
        return $this->params;
    }

    /**
     * The values of a name, an empty list when it is missing.
     *
     * @return list<string>
     */
    public function values(string $name): array
    {
        return $this->params[$name] ?? [];
    }

    /**
     * The first value of a name, as the widget reads a name that takes one
     * value (`q`, `page`, `sort`); null when it is missing.
     */
    public function first(string $name): ?string
    {
        return $this->params[$name][0] ?? null;
    }

    public function has(string $name): bool
    {
        return isset($this->params[$name]);
    }

    /**
     * Replace the values of a name; an empty list or empty string removes it.
     * The name goes at the end, as `URLSearchParams` puts a name it re-adds.
     *
     * @param string|int|float|list<string|int|float> $values
     */
    public function with(string $name, string|int|float|array $values): self
    {
        $params = $this->params;
        unset($params[$name]);
        foreach (is_array($values) ? $values : [$values] as $value) {
            $params = self::add($params, $name, (string) $value);
        }

        return new self($params);
    }

    public function without(string ...$names): self
    {
        return new self(array_diff_key($this->params, array_flip($names)));
    }

    /**
     * The query string without the leading `?`, a name repeated for each of
     * its values, encoded as a form (`+` for a space) like the widget's
     * `URLSearchParams`. Empty when there are no parameters.
     */
    public function toString(): string
    {
        $pairs = [];
        foreach ($this->params as $name => $values) {
            foreach ($values as $value) {
                $pairs[] = urlencode((string) $name) . '=' . urlencode($value);
            }
        }

        return implode('&', $pairs);
    }

    /**
     * `brand[]` and `brand[0]` are PHP's ways of writing `brand`.
     */
    private static function baseName(string $name): string
    {
        return (string) preg_replace('/\[\d*\]$/', '', $name);
    }

    /**
     * @param array<int|string, list<string>> $params
     * @return array<int|string, list<string>>
     */
    private static function add(array $params, string $name, string $value): array
    {
        if ($name === '' || $value === '' || in_array($value, $params[$name] ?? [], true)) {
            return $params;
        }
        $params[$name][] = $value;

        return $params;
    }
}
