<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\EventListener\DataContainer\Member;

use Contao\CoreBundle\DependencyInjection\Attribute\AsCallback;
use Contao\DataContainer;

/**
 * Disables the password widget in the backend while a member is linked to ChurchTools.
 */
#[AsCallback(table: 'tl_member', target: 'fields.password.attributes')]
final class FieldsPasswordAttributesListener
{
    /**
     * @param array<string, mixed> $attributes
     *
     * @return array<string, mixed>
     */
    public function __invoke(array $attributes, mixed $dc = null): array
    {
        if (!$dc instanceof DataContainer || !(int) $dc->id) {
            return $attributes;
        }

        $record = $dc->getCurrentRecord();
        $personId = \is_array($record) ? ($record['ct_person_id'] ?? null) : null;

        if (null !== $personId && '' !== (string) $personId && (int) $personId > 0) {
            $attributes['mandatory'] = false;
            $attributes['required'] = false;
            $attributes['disabled'] = true;
        }

        return $attributes;
    }
}
