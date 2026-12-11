<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class TranslationParityTest extends TestCase
{
    private const array EXPECTED_LOCALES = ['ar', 'de', 'en', 'es', 'fr', 'it', 'ja', 'nl', 'pl', 'pt', 'tr', 'zh_CN'];

    public function testAllTwelveLocalesHaveFullKeyParityWithEnglish(): void
    {
        $dir = dirname(__DIR__, 2) . '/translations';
        $enPath = $dir . '/LiveUXPageBuilderBundle.en.yaml';
        self::assertFileExists($enPath);

        $enKeys = $this->flatten(Yaml::parseFile($enPath));
        self::assertNotEmpty($enKeys);

        foreach (self::EXPECTED_LOCALES as $locale) {
            $path = sprintf('%s/LiveUXPageBuilderBundle.%s.yaml', $dir, $locale);
            self::assertFileExists($path, sprintf('Missing translation file for locale "%s".', $locale));

            $flat = $this->flatten(Yaml::parseFile($path));
            self::assertSame(
                array_keys($enKeys),
                array_keys($flat),
                sprintf('Translation keys for locale "%s" do not match English keys.', $locale),
            );

            foreach ($flat as $key => $value) {
                self::assertNotSame('', trim((string) $value), sprintf('Empty translation for %s:%s', $locale, $key));
                self::assertSame(
                    $this->extractPlaceholders($enKeys[$key]),
                    $this->extractPlaceholders($value),
                    sprintf('Placeholder mismatch for %s:%s', $locale, $key),
                );
            }
        }
    }

    public function testAllReferencedTranslationKeysExistInEnglishCatalog(): void
    {
        $root = dirname(__DIR__, 2);
        $enKeys = $this->flatten(Yaml::parseFile($root . '/translations/LiveUXPageBuilderBundle.en.yaml'));

        $referenced = [];
        foreach ([$root . '/templates', $root . '/src'] as $scanDir) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($scanDir));
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                    continue;
                }
                if (!in_array($file->getExtension(), ['twig', 'php'], true)) {
                    continue;
                }
                $content = file_get_contents($file->getPathname());
                if (!is_string($content)) {
                    continue;
                }
                if (preg_match_all("/(?:pb_trans|\\\$this->t)\(\s*'([a-zA-Z0-9_.-]+)'/", $content, $matches) > 0) {
                    foreach ($matches[1] as $key) {
                        $referenced[$key] = $file->getFilename();
                    }
                }
            }
        }

        self::assertNotEmpty($referenced);
        foreach ($referenced as $key => $sourceFile) {
            self::assertArrayHasKey($key, $enKeys, sprintf('Translation key "%s" referenced in %s is missing from en.yaml.', $key, $sourceFile));
        }
    }

    /**
     * @return list<string>
     */
    private function extractPlaceholders(string $text): array
    {
        if (preg_match_all('/%[a-zA-Z0-9_]+%/', $text, $matches) > 0) {
            $tokens = array_values(array_unique($matches[0]));
            sort($tokens);

            return $tokens;
        }

        return [];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, string>
     */
    private function flatten(array $data, string $prefix = ''): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $fullKey = $prefix === '' ? (string) $key : $prefix . '.' . $key;
            if (is_array($value)) {
                $out = array_merge($out, $this->flatten($value, $fullKey));
            } else {
                $out[$fullKey] = (string) $value;
            }
        }
        ksort($out);

        return $out;
    }
}
