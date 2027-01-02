<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Tests\Login;

use Contao\Widget;
use Koertho\ContaoChurchTools\Login\Security\FrontendAuthenticator;
use PHPUnit\Framework\TestCase;

final class DcaDefinitionTest extends TestCase
{
    private mixed $previousDca = null;
    private bool $hadDca = false;

    protected function setUp(): void
    {
        $this->hadDca = \array_key_exists('TL_DCA', $GLOBALS);
        if ($this->hadDca) {
            $this->previousDca = $GLOBALS['TL_DCA'];
        }
    }

    protected function tearDown(): void
    {
        if ($this->hadDca) {
            $GLOBALS['TL_DCA'] = $this->previousDca;
        } else {
            unset($GLOBALS['TL_DCA']);
        }
    }

    public function testMemberDcaDefinitionsAndNullEmptyValues(): void
    {
        $GLOBALS['TL_DCA']['tl_member'] = [
            'config' => ['sql' => ['keys' => ['id' => 'primary']]],
            'palettes' => [
                'default' => '{personal_legend},firstname,lastname;{login_legend},login;{account_legend},disable',
            ],
            'fields' => [],
        ];

        require \dirname(__DIR__, 2).'/contao/dca/tl_member.php';

        $palette = $GLOBALS['TL_DCA']['tl_member']['palettes']['default'];
        self::assertStringContainsString('{login_legend},login;{ct_legend},ct_person_id,ct_last_sync;{account_legend},disable', $palette);

        $personId = $GLOBALS['TL_DCA']['tl_member']['fields']['ct_person_id'];
        self::assertSame('natural', $personId['eval']['rgxp']);
        self::assertSame(1, $personId['eval']['minval']);
        self::assertTrue($personId['eval']['unique']);
        self::assertTrue($personId['eval']['doNotCopy']);
        self::assertSame(['type' => 'integer', 'unsigned' => true, 'notnull' => false, 'default' => null], $personId['sql']);
        self::assertNull(Widget::getEmptyValueByFieldType($personId['sql']));
        self::assertSame('unique', $GLOBALS['TL_DCA']['tl_member']['config']['sql']['keys']['ct_person_id']);

        $lastSync = $GLOBALS['TL_DCA']['tl_member']['fields']['ct_last_sync'];
        self::assertTrue($lastSync['eval']['readonly']);
        self::assertTrue($lastSync['eval']['disabled']);
        self::assertSame(['type' => 'integer', 'unsigned' => true, 'notnull' => false, 'default' => null], $lastSync['sql']);
        self::assertNull(Widget::getEmptyValueByFieldType($lastSync['sql']));
    }

    public function testMemberGroupDcaDefinitionsAllowMultiDefaultAndNonUniqueIdentifier(): void
    {
        $GLOBALS['TL_DCA']['tl_member_group'] = [
            'config' => ['sql' => ['keys' => ['id' => 'primary']]],
            'palettes' => [
                'default' => '{title_legend},name;{account_legend},disable',
            ],
            'fields' => [],
        ];

        require \dirname(__DIR__, 2).'/contao/dca/tl_member_group.php';

        $palette = $GLOBALS['TL_DCA']['tl_member_group']['palettes']['default'];
        self::assertStringContainsString('{title_legend},name;{ct_legend},ct_default_group,ct_group_identifier;{account_legend},disable', $palette);

        $defaultGroup = $GLOBALS['TL_DCA']['tl_member_group']['fields']['ct_default_group'];
        self::assertSame('checkbox', $defaultGroup['inputType']);
        self::assertTrue($defaultGroup['filter']);
        self::assertSame(['type' => 'boolean', 'default' => false], $defaultGroup['sql']);

        $identifier = $GLOBALS['TL_DCA']['tl_member_group']['fields']['ct_group_identifier'];
        self::assertArrayNotHasKey('unique', $identifier['eval']);
        self::assertArrayNotHasKey('ct_group_identifier', $GLOBALS['TL_DCA']['tl_member_group']['config']['sql']['keys']);
        self::assertSame(['type' => 'string', 'length' => 255, 'notnull' => false, 'default' => null], $identifier['sql']);
        self::assertNull(Widget::getEmptyValueByFieldType($identifier['sql']));
    }

    public function testContentDcaAddsOnlyPaletteWithoutNewColumns(): void
    {
        $GLOBALS['TL_DCA']['tl_content'] = [
            'palettes' => [],
            'fields' => [],
        ];

        require \dirname(__DIR__, 2).'/contao/dca/tl_content.php';

        $palette = $GLOBALS['TL_DCA']['tl_content']['palettes']['churchtools_login'] ?? '';
        self::assertNotSame('', $palette);
        self::assertStringContainsString('jumpTo,redirectBack', $palette);
        self::assertSame([], $GLOBALS['TL_DCA']['tl_content']['fields']);
    }

    public function testDcaTranslationsAreConsistentBetweenGermanAndEnglish(): void
    {
        $root = \dirname(__DIR__, 2);

        foreach (['contao_tl_member', 'contao_tl_member_group', 'contao_default', 'church_tools_login'] as $domain) {
            $de = require $root.'/translations/'.$domain.'.de.php';
            $en = require $root.'/translations/'.$domain.'.en.php';

            self::assertSame(array_keys($de), array_keys($en));
            foreach ($de as $key => $value) {
                self::assertIsString($value);
                self::assertNotSame('', trim($value), 'Empty DE translation for '.$key);
                self::assertIsString($en[$key]);
                self::assertNotSame('', trim($en[$key]), 'Empty EN translation for '.$key);
            }
        }

        $ctDe = require $root.'/translations/contao_default.de.php';
        self::assertArrayHasKey('CTE.churchtools_login.0', $ctDe);
        self::assertArrayHasKey('CTE.churchtools_login.1', $ctDe);

        $loginDe = require $root.'/translations/church_tools_login.de.php';
        $loginEn = require $root.'/translations/church_tools_login.en.php';
        foreach ([
            FrontendAuthenticator::ERROR_RATE_LIMITED,
            FrontendAuthenticator::ERROR_ACCESS_DENIED,
            FrontendAuthenticator::ERROR_STATE,
            FrontendAuthenticator::ERROR_ACCOUNT_UNAVAILABLE,
            FrontendAuthenticator::ERROR_GENERIC,
        ] as $errorKey) {
            self::assertArrayHasKey($errorKey, $loginDe);
            self::assertArrayHasKey($errorKey, $loginEn);
        }
    }
}
