<?php

declare(strict_types=1);

use Contao\CoreBundle\DataContainer\PaletteManipulator;

PaletteManipulator::create()
    ->addLegend('ct_legend', 'login_legend', PaletteManipulator::POSITION_AFTER)
    ->addField(['ct_person_id', 'ct_last_sync'], 'ct_legend', PaletteManipulator::POSITION_APPEND)
    ->applyToPalette('default', 'tl_member');

$GLOBALS['TL_DCA']['tl_member']['fields']['ct_person_id'] = [
    'exclude' => true,
    'search' => true,
    'inputType' => 'text',
    'default' => null,
    'eval' => [
        'rgxp' => 'natural',
        'minval' => 1,
        'maxval' => 4294967295,
        'unique' => true,
        'doNotCopy' => true,
        'nospace' => true,
        'tl_class' => 'w50',
    ],
    'sql' => ['type' => 'integer', 'unsigned' => true, 'notnull' => false, 'default' => null],
];

$GLOBALS['TL_DCA']['tl_member']['fields']['ct_last_sync'] = [
    'exclude' => true,
    'inputType' => 'text',
    'default' => null,
    'eval' => [
        'rgxp' => 'datim',
        'readonly' => true,
        'disabled' => true,
        'doNotCopy' => true,
        'doNotSaveEmpty' => true,
        'versionize' => false,
        'tl_class' => 'w50',
    ],
    'sql' => ['type' => 'integer', 'unsigned' => true, 'notnull' => false, 'default' => null],
];

$GLOBALS['TL_DCA']['tl_member']['config']['sql']['keys']['ct_person_id'] = 'unique';
