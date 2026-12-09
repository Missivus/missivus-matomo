<?php

/**
 * Missivus — send Matomo email through the Microsoft Graph API.
 *
 * @link    https://github.com/Missivus/missivus-matomo
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Missivus\tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Every translation carries exactly en.json's keys, and in each string exactly the placeholders,
 * HTML tags and links of the English one. A key that is missing falls back to English, an extra key
 * is dead, and a lost %1$s or tag breaks the sentence it belongs to; none of that shows until
 * someone reads the page in that language.
 *
 * @group Missivus
 */
class LangFilesTest extends TestCase
{
    /** Matomo core's own file names: pt is Portugal (pt-br is Brazil), es is Spain (es-ar is Argentina). */
    const SHIPPED = array('es', 'fr', 'it', 'pt');

    public function testTheShippedLanguagesArePresent()
    {
        foreach (self::SHIPPED as $code) {
            $this->assertTrue(is_file(self::dir() . '/' . $code . '.json'), 'lang/' . $code . '.json is missing');
        }
    }

    public function testEveryLanguageHasExactlyTheEnglishKeys()
    {
        $english = self::load('en');

        foreach (self::translations() as $code) {
            $translated = self::load($code);
            $missing = array_diff_key($english, $translated);
            $extra = array_diff_key($translated, $english);

            $this->assertSame(array(), array_keys($missing), $code . '.json is missing ' . implode(', ', array_keys($missing)));
            $this->assertSame(array(), array_keys($extra), $code . '.json has keys en.json does not: ' . implode(', ', array_keys($extra)));
        }
    }

    public function testEveryStringKeepsTheEnglishPlaceholders()
    {
        $english = self::load('en');

        foreach (self::translations() as $code) {
            foreach (self::load($code) as $key => $value) {
                if (!isset($english[$key])) {
                    continue;   // reported by the key test
                }

                $this->assertTrue(is_string($value) && trim($value) !== '', $code . ' ' . $key . ' is empty');
                $expected = self::placeholders($english[$key]);
                $actual = self::placeholders($value);
                $this->assertSame($expected, $actual, $code . ' ' . $key . ': expected [' . implode(' ', $expected) . '], found [' . implode(' ', $actual) . ']');
            }
        }
    }

    /**
     * printf placeholders (%s, %1$s, %%), HTML tags and URLs, sorted: order may change between
     * languages, the set may not.
     *
     * @param string $text
     * @return string[]
     */
    private static function placeholders($text)
    {
        preg_match_all('~%%|%(?:\d+\$)?[a-z]|</?[a-z][^>]*>|https?://[^\s"\'<>]+~i', $text, $matches);
        $found = $matches[0];
        sort($found);

        return $found;
    }

    /**
     * @param string $code
     * @return array<string, string> "Section_Key" => text, as Piwik::translate() addresses them.
     */
    private static function load($code)
    {
        $file = self::dir() . '/' . $code . '.json';
        $json = json_decode((string) file_get_contents($file), true);

        if (!is_array($json)) {
            throw new \RuntimeException('lang/' . $code . '.json is not valid JSON: ' . json_last_error_msg());
        }

        $flat = array();
        foreach ($json as $section => $strings) {
            foreach ((array) $strings as $key => $value) {
                $flat[$section . '_' . $key] = $value;
            }
        }

        return $flat;
    }

    /**
     * @return string[] Every language code in lang/ except en.
     */
    private static function translations()
    {
        $codes = array();
        foreach (glob(self::dir() . '/*.json') as $file) {
            $code = basename($file, '.json');
            if ($code !== 'en') {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * @return string
     */
    private static function dir()
    {
        return dirname(__DIR__, 2) . '/lang';
    }
}
