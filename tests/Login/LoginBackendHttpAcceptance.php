<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Tests\Login;

use Doctrine\DBAL\Connection;

/** Exercises authenticated Contao backend forms, DB nullability, and disabled OAuth routes. */
final class LoginBackendHttpAcceptance
{
    public static function run(Connection $db, \Closure $request, \Closure $check, string $prefix, int $seriesTemplateId): void
    {
        $memberId = null;
        $groupId = null;
        $contentId = null;

        try {
            $db->insert('tl_member', [
                'username' => $prefix.'_mem',
                'email' => $prefix.'@example.invalid',
                'firstname' => 'Test',
                'lastname' => 'Member',
                'password' => '',
                'ct_person_id' => 424242,
                'login' => 1,
                'tstamp' => time(),
                'dateAdded' => time(),
            ]);
            $memberId = (int) $db->lastInsertId();

            $memberEditPath = '/contao?do=member&act=edit&id='.$memberId;
            $memberForm = $request($memberEditPath);
            $check(200 === $memberForm[0], 'Authenticated member edit HTTP '.$memberForm[0]);
            $check(str_contains($memberForm[1], 'name="ct_person_id"'), 'Member edit renders ct_person_id field');
            $check(str_contains($memberForm[1], 'name="ct_last_sync"'), 'Member edit renders ct_last_sync field');
            $check(str_contains($memberForm[1], 'regular Contao password login is disabled'), 'Member edit warns about password login lock');
            $check(self::hasDisabledControl($memberForm[1], 'tl_member', 'password'), 'Member edit disables password field for ChurchTools member');

            $memberPost = self::controls($memberForm[1], 'tl_member');
            $check(!\array_key_exists('password', $memberPost), 'Disabled password field is excluded from submitted controls');
            $memberPost['firstname'] = 'Edited';
            $memberPost['save'] = '1';
            $editedMember = $request($memberEditPath, $memberPost);
            $check($editedMember[0] < 400, 'Saving ChurchTools member with empty password succeeds; HTTP '.$editedMember[0]);

            $editedRow = $db->fetchAssociative('SELECT firstname, password, ct_person_id FROM tl_member WHERE id = ?', [$memberId]);
            $check(
                \is_array($editedRow)
                && 'Edited' === $editedRow['firstname']
                && '' === $editedRow['password']
                && 424242 === (int) $editedRow['ct_person_id'],
                'Edited ChurchTools member keeps empty password and ct_person_id',
            );

            $memberReloaded = $request($memberEditPath);
            $memberClearPost = self::controls($memberReloaded[1], 'tl_member');
            $memberClearPost['ct_person_id'] = '';
            $memberClearPost['save'] = '1';
            $savedMember = $request($memberEditPath, $memberClearPost);
            $check($savedMember[0] < 400, 'Clearing ct_person_id saves successfully; HTTP '.$savedMember[0]);
            $check(
                null === $db->fetchOne('SELECT ct_person_id FROM tl_member WHERE id = ?', [$memberId]),
                'Emptied ct_person_id persists as SQL NULL',
            );

            $db->insert('tl_member_group', [
                'name' => $prefix.'_grp',
                'tstamp' => time(),
            ]);
            $groupId = (int) $db->lastInsertId();

            $groupEditPath = '/contao?do=mgroup&act=edit&id='.$groupId;
            $groupForm = $request($groupEditPath);
            $check(200 === $groupForm[0], 'Authenticated member group edit HTTP '.$groupForm[0]);
            $check(str_contains($groupForm[1], 'name="ct_default_group"'), 'Member group edit renders ct_default_group field');
            $check(str_contains($groupForm[1], 'name="ct_group_identifier"'), 'Member group edit renders ct_group_identifier field');

            $groupPost = self::controls($groupForm[1], 'tl_member_group');
            $groupPost['ct_default_group'] = '1';
            $groupPost['ct_group_identifier'] = 'Technik_Leiter';
            $groupPost['save'] = '1';
            $savedGroup = $request($groupEditPath, $groupPost);
            $check($savedGroup[0] < 400, 'Saving ChurchTools member group settings succeeds; HTTP '.$savedGroup[0]);

            $groupRow = $db->fetchAssociative('SELECT ct_default_group, ct_group_identifier FROM tl_member_group WHERE id = ?', [$groupId]);
            $check(
                \is_array($groupRow)
                && 1 === (int) $groupRow['ct_default_group']
                && 'Technik_Leiter' === $groupRow['ct_group_identifier'],
                'Member group ct_default_group and ct_group_identifier saved accurately',
            );

            $groupFormCleared = $request($groupEditPath);
            $groupClearPost = self::controls($groupFormCleared[1], 'tl_member_group');
            $groupClearPost['ct_group_identifier'] = '';
            $groupClearPost['save'] = '1';
            $savedClearedGroup = $request($groupEditPath, $groupClearPost);
            $check($savedClearedGroup[0] < 400, 'Clearing ct_group_identifier succeeds; HTTP '.$savedClearedGroup[0]);
            $check(
                null === $db->fetchOne('SELECT ct_group_identifier FROM tl_member_group WHERE id = ?', [$groupId]),
                'Emptied ct_group_identifier persists as SQL NULL',
            );

            $db->insert('tl_content', [
                'ptable' => 'tl_ct_series_templates',
                'pid' => $seriesTemplateId,
                'type' => 'churchtools_login',
                'tstamp' => time(),
            ]);
            $contentId = (int) $db->lastInsertId();

            $contentList = $request('/contao?do=ct_series&table=tl_content&id='.$seriesTemplateId);
            $check(200 === $contentList[0], 'Authenticated content element list HTTP '.$contentList[0]);
            $check(str_contains($contentList[1], 'ChurchTools login'), 'Backend displays churchtools_login element label');
            $check(str_contains($contentList[1], 'ChurchTools login is not enabled.'), 'Backend preview shows disabled status');
            $check(str_contains($contentList[1], '/_churchtools/oauth/callback'), 'Backend preview displays callback redirect URI');

            $startResponse = $request('/_churchtools/oauth/start');
            $check(404 === $startResponse[0], 'Disabled OAuth start route returns HTTP 404');

            $callbackResponse = $request('/_churchtools/oauth/callback');
            $check(404 === $callbackResponse[0], 'Disabled OAuth callback route returns HTTP 404');
        } finally {
            if (null !== $contentId) {
                $db->delete('tl_content', ['id' => $contentId]);
                $db->delete('tl_version', ['fromTable' => 'tl_content', 'pid' => $contentId]);
            }
            if (null !== $memberId) {
                $db->delete('tl_version', ['fromTable' => 'tl_member', 'pid' => $memberId]);
                $db->delete('tl_member', ['id' => $memberId]);
            }
            if (null !== $groupId) {
                $db->delete('tl_version', ['fromTable' => 'tl_member_group', 'pid' => $groupId]);
                $db->delete('tl_member_group', ['id' => $groupId]);
            }
        }
    }

    /**
     * Collects successful HTML form controls exactly as submitted by a browser.
     *
     * @return array<string, mixed>
     */
    private static function controls(string $html, string $formId): array
    {
        $document = new \DOMDocument();
        @$document->loadHTML($html);
        $xpath = new \DOMXPath($document);
        $pairs = [];

        foreach ($xpath->query('//form[@id="'.$formId.'"]//*[@name]') as $control) {
            if ($control->hasAttribute('disabled')) {
                continue;
            }

            $name = $control->getAttribute('name');
            $type = $control->getAttribute('type');

            if (\in_array($type, ['submit', 'button'], true) || (\in_array($type, ['checkbox', 'radio'], true) && !$control->hasAttribute('checked'))) {
                continue;
            }

            if ('textarea' === $control->tagName) {
                $values = [$control->textContent];
            } elseif ('select' === $control->tagName) {
                $values = [];
                foreach ($control->getElementsByTagName('option') as $option) {
                    if ($option->hasAttribute('selected')) {
                        $values[] = $option->getAttribute('value');
                    }
                }
                if ([] === $values && $control->getElementsByTagName('option')->length > 0) {
                    $values[] = $control->getElementsByTagName('option')->item(0)->getAttribute('value');
                }
            } else {
                $values = [$control->getAttribute('value')];
            }

            foreach ($values as $value) {
                $pairs[] = rawurlencode($name).'='.rawurlencode($value);
            }
        }

        parse_str(implode('&', $pairs), $post);
        if (($post['FORM_SUBMIT'] ?? null) !== $formId || !isset($post['REQUEST_TOKEN'])) {
            throw new \RuntimeException('Expected a native form with CSRF field for '.$formId.'.');
        }

        return $post;
    }

    private static function hasDisabledControl(string $html, string $formId, string $name): bool
    {
        $document = new \DOMDocument();
        @$document->loadHTML($html);
        $xpath = new \DOMXPath($document);
        $nodes = $xpath->query('//form[@id="'.$formId.'"]//*[@name="'.$name.'"]');

        if (false === $nodes || 0 === $nodes->length) {
            return false;
        }

        foreach ($nodes as $node) {
            if ($node instanceof \DOMElement && $node->hasAttribute('disabled')) {
                return true;
            }
        }

        return false;
    }
}
