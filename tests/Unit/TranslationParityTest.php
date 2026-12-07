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
            }
        }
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
