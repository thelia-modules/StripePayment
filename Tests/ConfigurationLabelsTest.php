<?php

declare(strict_types=1);

namespace StripePayment\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Every text the configuration page takes from the back-office domain of the module has its French.
 */
final class ConfigurationLabelsTest extends TestCase
{
    public function testTheConfigurationPageIsTranslatedIntoFrench(): void
    {
        $template = (string) file_get_contents(__DIR__.'/../templates/backOffice/default-twig/stripepayment-configuration.html.twig');
        $dictionary = __DIR__.'/../I18n/backOffice/default/fr_FR.php';
        $french = is_file($dictionary) ? require $dictionary : [];

        self::assertGreaterThan(0, preg_match_all("/'([^']+)'\\|trans\\(\\{\\}, 'stripepayment\\.bo\\.default'\\)/", $template, $texts));
        self::assertSame([], array_values(array_diff($texts[1], array_keys($french))));
    }
}
