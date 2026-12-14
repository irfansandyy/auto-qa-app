<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * TRACE ships English and Indonesian. Every English string must have an
 * Indonesian counterpart with the same placeholders, so switching the language
 * in Settings never shows a raw translation key or drops a value.
 */
class TranslationParityTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function translationFiles(): array
    {
        $files = glob(dirname(__DIR__, 2).'/resources/lang/en/*.php') ?: [];
        $cases = [];

        foreach ($files as $file) {
            $name = basename($file, '.php');
            $cases[$name] = [$name];
        }

        return $cases;
    }

    /**
     * @param  array<mixed>  $lines
     * @return array<string, mixed>
     */
    private function flatten(array $lines, string $prefix = ''): array
    {
        $flat = [];

        foreach ($lines as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (is_array($value)) {
                $flat += $this->flatten($value, $path);
            } else {
                $flat[$path] = $value;
            }
        }

        return $flat;
    }

    /** @return array<string, mixed> */
    private function load(string $locale, string $file): array
    {
        $path = lang_path("{$locale}/{$file}.php");
        $this->assertFileExists($path, "Missing {$locale} translation file {$file}.php.");

        $lines = require $path;
        $this->assertIsArray($lines, "{$locale}/{$file}.php must return an array.");

        return $this->flatten($lines);
    }

    /** @return list<string> */
    private function placeholders(string $line): array
    {
        preg_match_all('/:([a-zA-Z_][a-zA-Z0-9_]*)/', $line, $matches);
        $names = array_map('strtolower', $matches[1]);
        sort($names);

        return array_values(array_unique($names));
    }

    public function test_english_translation_files_exist(): void
    {
        $this->assertNotEmpty(self::translationFiles());
    }

    #[DataProvider('translationFiles')]
    public function test_indonesian_file_has_every_english_key(string $file): void
    {
        $missing = array_keys(array_diff_key($this->load('en', $file), $this->load('id', $file)));

        $this->assertSame([], $missing, "id/{$file}.php is missing keys: ".implode(', ', $missing));
    }

    #[DataProvider('translationFiles')]
    public function test_indonesian_file_has_no_orphan_keys(string $file): void
    {
        $orphans = array_keys(array_diff_key($this->load('id', $file), $this->load('en', $file)));

        $this->assertSame([], $orphans, "id/{$file}.php has keys that English does not use: ".implode(', ', $orphans));
    }

    #[DataProvider('translationFiles')]
    public function test_placeholders_match_between_languages(string $file): void
    {
        $english = $this->load('en', $file);
        $indonesian = $this->load('id', $file);

        foreach ($english as $key => $line) {
            if (! is_string($line) || ! is_string($indonesian[$key] ?? null)) {
                continue;
            }

            $this->assertSame(
                $this->placeholders($line),
                $this->placeholders($indonesian[$key]),
                "Placeholders differ for {$file}.{$key}.",
            );
        }
    }

    #[DataProvider('translationFiles')]
    public function test_no_translation_is_left_empty(string $file): void
    {
        foreach (['en', 'id'] as $locale) {
            foreach ($this->load($locale, $file) as $key => $line) {
                if (is_string($line)) {
                    $this->assertNotSame('', trim($line), "{$locale}/{$file}.{$key} is empty.");
                }
            }
        }
    }

    #[DataProvider('translationFiles')]
    public function test_value_types_match_between_languages(string $file): void
    {
        $english = $this->load('en', $file);
        $indonesian = $this->load('id', $file);

        foreach ($english as $key => $line) {
            if (array_key_exists($key, $indonesian)) {
                $this->assertSame(get_debug_type($line), get_debug_type($indonesian[$key]), "Type differs for {$file}.{$key}.");
            }
        }
    }

    public function test_brand_name_is_written_as_trace_in_both_languages(): void
    {
        foreach (['en', 'id'] as $locale) {
            foreach (glob(lang_path("{$locale}/*.php")) ?: [] as $path) {
                $contents = (string) file_get_contents($path);

                $this->assertDoesNotMatchRegularExpression(
                    '/T\.R\.A\.C\.E\.|TRACE QA|Trace AI/',
                    $contents,
                    basename(dirname($path)).'/'.basename($path).' uses a retired product name.',
                );
            }
        }
    }
}
