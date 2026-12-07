<?php

declare(strict_types=1);

use Contao\CoreBundle\DataContainer\PaletteManipulator;

PaletteManipulator::create()
    ->addLegend('ct_legend', 'title_legend', PaletteManipulator::POSITION_AFTER)
    ->addField(['ct_default_group', 'ct_group_identifier'], 'ct_legend', PaletteManipulator::POSITION_APPEND)
    ->applyToPalette('default', 'tl_member_group');

$GLOBALS['TL_DCA']['tl_member_group']['fields']['ct_default_group'] = [
    'exclude' => true,
    'filter' => true,
    'inputType' => 'checkbox',
    'eval' => ['tl_class' => 'w50 m12'],
    'sql' => ['type' => 'boolean', 'default' => false],
];

$GLOBALS['TL_DCA']['tl_member_group']['fields']['ct_group_identifier'] = [
    'exclude' => true,
    'search' => true,
    'filter' => true,
    'inputType' => 'text',
    'default' => null,
    'eval' => ['maxlength' => 255, 'doNotCopy' => true, 'tl_class' => 'w50'],
    'sql' => ['type' => 'string', 'length' => 255, 'notnull' => false, 'default' => null],
];
