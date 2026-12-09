<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Tests\EventListener\DataContainer\Member;

use Contao\DataContainer;
use Koertho\ContaoChurchTools\EventListener\DataContainer\Member\FieldsPasswordAttributesListener;
use PHPUnit\Framework\TestCase;

final class FieldsPasswordAttributesListenerTest extends TestCase
{
    public function testDisablesPasswordAttributesWhenLinkedToChurchTools(): void
    {
        $listener = new FieldsPasswordAttributesListener();
        $input = [
            'name' => 'password',
            'mandatory' => true,
            'required' => true,
            'tl_class' => 'w50',
        ];

        $dcInt = $this->createDataContainer(12, ['id' => 12, 'ct_person_id' => 42]);
        self::assertSame([
            'name' => 'password',
            'mandatory' => false,
            'required' => false,
            'tl_class' => 'w50',
            'disabled' => true,
        ], $listener($input, $dcInt));

        $dcString = $this->createDataContainer(12, ['id' => 12, 'ct_person_id' => '99']);
        self::assertSame([
            'name' => 'password',
            'mandatory' => false,
            'required' => false,
            'tl_class' => 'w50',
            'disabled' => true,
        ], $listener($input, $dcString));
    }

    public function testLeavesAttributesUnchangedWhenUnlinked(): void
    {
        $listener = new FieldsPasswordAttributesListener();
        $input = [
            'name' => 'password',
            'mandatory' => true,
            'required' => true,
        ];

        foreach ([null, '', 0, '0'] as $personId) {
            $dc = $this->createDataContainer(12, ['id' => 12, 'ct_person_id' => $personId]);
            self::assertSame($input, $listener($input, $dc));
        }
    }

    public function testIgnoresNonDataContainerOrMissingRecord(): void
    {
        $listener = new FieldsPasswordAttributesListener();
        $input = [
            'name' => 'password',
            'mandatory' => true,
            'required' => true,
        ];

        self::assertSame($input, $listener($input, null));
        self::assertSame($input, $listener($input, new \stdClass()));
        self::assertSame($input, $listener($input, $this->createDataContainer(0, ['id' => 0, 'ct_person_id' => 42])));
        self::assertSame($input, $listener($input, $this->createDataContainer(12, null)));
    }

    /**
     * @param array<string, mixed>|null $record
     */
    private function createDataContainer(int $id, ?array $record): DataContainer
    {
        return new class($id, $record) extends DataContainer {
            /** @param array<string, mixed>|null $record */
            public function __construct(int $id, private readonly ?array $record)
            {
                $this->intId = $id;
            }

            public function getPalette(): string
            {
                return 'default';
            }

            protected function save($varValue): void
            {
            }

            /** @return array<string, mixed>|null */
            public function getCurrentRecord(int|string|null $id = null, ?string $table = null): ?array
            {
                return $this->record;
            }
        };
    }
}
