<?php
namespace EWW\Dpf\Services\FeUser;

/**
 * Resolves the mapping paths of the external data services (FIS, GND, ROR, ...)
 * against a decoded JSON response.
 *
 * A path is a chain of segments separated by "->". A segment is a property name,
 * optionally followed by selectors in square brackets:
 *
 *   [N]     picks the element at position N of the list
 *   [k=v]   keeps the list elements whose property k equals v, or is a list containing v;
 *           when it is the last selector of a segment, the first match is picked
 *
 * A list that is walked through without a selector fans out: the rest of the path is
 * applied to every element and the result is marked as multiple.
 *
 *   names[types=ror_display]->value        value of the name marked as display name
 *   locations[0]->geonames_details->name   city of the first location
 *   names->value                           every name
 */
class ApiMappingPath
{
    /**
     * @param mixed $data decoded JSON response
     * @param string $path mapping path
     * @return array{0: array, 1: bool} the values found and whether they stem from a fan-out
     */
    public static function resolve($data, string $path): array
    {
        $nodes = [$data];
        $multiple = false;

        foreach (explode('->', $path) as $segment) {
            [$property, $selectors] = self::parseSegment($segment);
            $next = [];

            foreach ($nodes as $node) {
                if (is_array($node)) {
                    $multiple = true;
                }
                foreach (self::step(is_array($node) ? $node : [$node], $property, $selectors) as $value) {
                    $next[] = $value;
                }
            }

            $nodes = $next;
        }

        return [$nodes, $multiple];
    }

    /**
     * Applies one segment to the items of a node.
     *
     * @param array $items
     * @param string[] $selectors
     * @return array
     */
    private static function step(array $items, string $property, array $selectors): array
    {
        $found = [];
        foreach ($items as $item) {
            if (!is_object($item)) {
                // Scalars carry no properties, keep them.
                if ($item !== null && $item !== '') {
                    $found[] = $item;
                }
                continue;
            }
            $value = isset($item->{$property}) ? self::select($item->{$property}, $selectors) : null;
            if ($value !== null) {
                $found[] = $value;
            }
        }

        return $found;
    }

    /**
     * @return array{0: string, 1: string[]}
     */
    private static function parseSegment(string $segment): array
    {
        $property = trim($segment);
        $selectors = [];

        if (preg_match('/^([^\[]*)((?:\[[^\]]*\])+)$/', $property, $match)) {
            $property = trim($match[1]);
            preg_match_all('/\[([^\]]*)\]/', $match[2], $parts);
            $selectors = $parts[1];
        }

        return [$property, $selectors];
    }

    /**
     * @param mixed $value
     * @param string[] $selectors
     * @return mixed null when nothing is selected
     */
    private static function select($value, array $selectors)
    {
        $last = null;
        foreach ($selectors as $selector) {
            if (!is_array($value)) {
                return null;
            }
            $last = $selector;
            if (ctype_digit($selector)) {
                $value = $value[(int)$selector] ?? null;
                continue;
            }
            $value = self::filter($value, $selector);
        }

        if ($last !== null && !ctype_digit($last) && is_array($value)) {
            return $value[0] ?? null;
        }

        return $value;
    }

    private static function filter(array $list, string $selector): array
    {
        $parts = explode('=', $selector, 2);
        if (count($parts) !== 2) {
            return [];
        }

        $matches = [];
        foreach ($list as $element) {
            if (!is_object($element) || !isset($element->{$parts[0]})) {
                continue;
            }
            $actual = $element->{$parts[0]};
            if ($actual === $parts[1] || (is_array($actual) && in_array($parts[1], $actual, true))) {
                $matches[] = $element;
            }
        }

        return $matches;
    }
}
