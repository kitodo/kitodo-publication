<?php

/*
 * This file is part of the TYPO3 CMS project.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 */

namespace EWW\Dpf\Helper;

/**
 * Phrases in quotation marks and AND, OR, NOT in the search input of visitors.
 *
 * Builds a simple_query_string query. It never fails on unfinished input, and
 * the input cannot name fields or use regular expressions, unlike query_string.
 */
class SearchOperators
{
    // The input comes from anyone. These limits keep a query small.
    const MAX_LENGTH = 500;
    const MAX_OPERATORS = 20;

    // Wildcards, fuzzy search and distances are left out, they can be slow.
    const FLAGS = 'AND|OR|NOT|PHRASE|PRECEDENCE|WHITESPACE|ESCAPE';

    /**
     * @param string $input
     * @param array  $options further options of simple_query_string
     * @return array|null null if the input has no operators, or too many
     */
    public static function query($input, array $options = [])
    {
        $translated = self::translate($input);
        if ($translated === null) {
            return null;
        }

        return ['simple_query_string' => [
            'query' => $translated,
            'default_operator' => 'and',
            'flags' => self::FLAGS,
        ] + $options];
    }

    /**
     * @param string $input
     * @return string|null input for simple_query_string, null if there are no operators, or too many
     */
    public static function translate($input)
    {
        $parts = self::parts($input);
        $phrases = preg_grep('/^".*[^\s"].*"$/su', $parts);
        $operators = $phrases + preg_grep('/^(AND|OR|NOT)$/', $parts);
        $brackets = preg_grep('/^[()]$/', $parts);
        if (!$operators || count($operators) + count($brackets) > self::MAX_OPERATORS) {
            return null;
        }

        $signs = ['AND' => '+', 'OR' => '|', 'NOT' => '-', '(' => '(', ')' => ')'];
        $result = '';
        foreach ($parts as $key => $part) {
            if (isset($signs[$part])) {
                $result .= $signs[$part];
            } elseif (isset($phrases[$key])) {
                $result .= str_replace('\\', '\\\\', $part);
            } elseif (trim($part) !== '' || ($parts[$key - 1] ?? '') !== 'NOT') {
                // The space after NOT is left out: "- word" does not exclude the word.
                $result .= preg_replace('/[+|"*~\\\\()-]/', '\\\\$0', $part);
            }
        }

        return $result;
    }

    /**
     * @param string $input
     * @return bool one of several words is enough
     */
    public static function hasOr($input)
    {
        return in_array('OR', self::parts($input), true);
    }

    /**
     * @param string $input
     * @return array phrases with their quotation marks, words, brackets and spaces
     */
    private static function parts($input)
    {
        if (!is_string($input) || !mb_check_encoding($input, 'UTF-8') || mb_strlen($input, 'UTF-8') > self::MAX_LENGTH) {
            return [];
        }
        preg_match_all('/"[^"]*"|\s+|[()"]|[^\s()"]+/u', str_replace(['„', '“', '”'], '"', $input), $matches);

        return $matches[0];
    }
}
