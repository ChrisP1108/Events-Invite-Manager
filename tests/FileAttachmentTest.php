<?php

declare(strict_types=1);

namespace EventsInviteManager\Tests;

use EventsInviteManager\Admin\Pages\EventsManager\SubPages\BudgetItemsPage;
use EventsInviteManager\Admin\Pages\EventsManager\SubPages\EventNotesSection;
use EventsInviteManager\Database\DatabaseManager;
use EventsInviteManager\Models\BudgetItem;
use EventsInviteManager\Models\EventNote;
use EventsInviteManager\Models\FileAttachment;

/**
 * File attachments on budget items and event notes (schema v50,
 * eim_attachment_map): ordering, sanitizing, isolation between entity
 * types, and cleanup when either side is deleted.
 */
final class FileAttachmentTest extends TestCase
{
    /** @var int[] Media Library attachments created by a test. */
    private array $attachmentIds = [];

    /** @var int[] */
    private array $budgetItemIds = [];

    /** @var int[] */
    private array $noteIds = [];

    private int $pageId = 0;

    public function tearDown(): void
    {
        $_POST = [];
        foreach ($this->noteIds as $id) {
            EventNote::delete($id);
        }
        foreach ($this->budgetItemIds as $id) {
            BudgetItem::delete($id);
        }
        foreach ($this->attachmentIds as $id) {
            wp_delete_attachment($id, true);
        }
        if ($this->pageId > 0) {
            wp_delete_post($this->pageId, true);
        }
        parent::tearDown();
    }

    public function testSyncKeepsOrderDropsDuplicatesAndNonAttachments(): void
    {
        $item = $this->budgetItem();
        [$a, $b, $c] = [$this->attachment('quote.pdf'), $this->attachment('receipt.pdf'), $this->attachment('photo.jpg', 'image/jpeg')];
        $this->pageId = (int) wp_insert_post(['post_type' => 'page', 'post_title' => 'EIM TEST page', 'post_status' => 'draft']);

        FileAttachment::sync(FileAttachment::ENTITY_BUDGET_ITEM, $item, [$b, (string) $a, $b, $this->pageId, 0, -4, 999999999]);
        $this->assertSame([$b, $a], FileAttachment::idsFor(FileAttachment::ENTITY_BUDGET_ITEM, $item), 'order kept, duplicates and non-attachments dropped');

        FileAttachment::sync(FileAttachment::ENTITY_BUDGET_ITEM, $item, [$c, $a]);
        $this->assertSame([$c, $a], FileAttachment::idsFor(FileAttachment::ENTITY_BUDGET_ITEM, $item), 'removed file unlinked, new order saved');
        $this->assertSame(2, $this->linkCount(FileAttachment::ENTITY_BUDGET_ITEM, $item));

        FileAttachment::sync(FileAttachment::ENTITY_BUDGET_ITEM, $item, []);
        $this->assertSame([], FileAttachment::idsFor(FileAttachment::ENTITY_BUDGET_ITEM, $item), 'empty list clears');
        $this->assertTrue(get_post($a) instanceof \WP_Post, 'unlinking never deletes the media file');
    }

    public function testEntityTypesAreIsolatedAndBatchLookupWorks(): void
    {
        $item  = $this->budgetItem();
        $other = $this->budgetItem();
        $pdf   = $this->attachment('invoice.pdf');
        $img   = $this->attachment('logo.png', 'image/png');

        FileAttachment::sync(FileAttachment::ENTITY_BUDGET_ITEM, $item, [$pdf]);
        FileAttachment::sync(FileAttachment::ENTITY_EVENT_NOTE, $item, [$img]); // same numeric ID, other type
        FileAttachment::sync(FileAttachment::ENTITY_BUDGET_ITEM, $other, [$img, $pdf]);

        $this->assertSame([$pdf], FileAttachment::idsFor(FileAttachment::ENTITY_BUDGET_ITEM, $item));
        $this->assertSame([$img], FileAttachment::idsFor(FileAttachment::ENTITY_EVENT_NOTE, $item));

        $map = FileAttachment::idsForMany(FileAttachment::ENTITY_BUDGET_ITEM, [$item, $other, 0]);
        $this->assertSame([$item => [$pdf], $other => [$img, $pdf]], $map);

        $files = FileAttachment::describe([$pdf]);
        $this->assertSame(1, count($files));
        $this->assertSame('pdf', $files[0]['kind']);
        $this->assertSame('invoice.pdf', $files[0]['filename']);
        $this->assertSame('application/pdf', FileAttachment::exportRows($files)[0]['mime_type']);

        FileAttachment::deleteForEntity(FileAttachment::ENTITY_EVENT_NOTE, $item);
    }

    public function testDeletingRecordsUnlinksTheirFiles(): void
    {
        $event = $this->fx->event(['name' => 'Files Event [EIM TEST]']);
        $note  = EventNote::create($event, 'Quote attached [EIM TEST]', 0);
        $this->assertTrue(is_int($note));
        $this->noteIds[] = $note;
        $item  = $this->budgetItem();
        $pdf   = $this->attachment('quote.pdf');

        FileAttachment::sync(FileAttachment::ENTITY_EVENT_NOTE, $note, [$pdf]);
        FileAttachment::sync(FileAttachment::ENTITY_BUDGET_ITEM, $item, [$pdf]);

        EventNote::delete($note);
        $this->assertSame(0, $this->linkCount(FileAttachment::ENTITY_EVENT_NOTE, $note), 'note delete unlinks');

        BudgetItem::delete($item);
        $this->budgetItemIds = [];
        $this->assertSame(0, $this->linkCount(FileAttachment::ENTITY_BUDGET_ITEM, $item), 'budget item delete unlinks');
        $this->assertTrue(get_post($pdf) instanceof \WP_Post, 'media file kept');

        // deleteForEvent (event deletion) also unlinks its notes' files.
        $note2 = EventNote::create($event, 'Second [EIM TEST]', 0);
        $this->noteIds[] = $note2;
        FileAttachment::sync(FileAttachment::ENTITY_EVENT_NOTE, $note2, [$pdf]);
        EventNote::deleteForEvent($event);
        $this->assertSame(0, $this->linkCount(FileAttachment::ENTITY_EVENT_NOTE, $note2), 'event delete unlinks note files');
    }

    public function testDeletingMediaFileRemovesItsLinks(): void
    {
        $item = $this->budgetItem();
        $keep = $this->attachment('keep.pdf');
        $gone = $this->attachment('gone.pdf');

        FileAttachment::sync(FileAttachment::ENTITY_BUDGET_ITEM, $item, [$gone, $keep]);
        wp_delete_attachment($gone, true);
        $this->attachmentIds = array_values(array_diff($this->attachmentIds, [$gone]));

        $this->assertSame([$keep], FileAttachment::idsFor(FileAttachment::ENTITY_BUDGET_ITEM, $item));
        $this->assertSame(1, $this->linkCount(FileAttachment::ENTITY_BUDGET_ITEM, $item), 'delete_attachment hook removed the row');
    }

    public function testSaveHandlersSyncPostedFiles(): void
    {
        $item = $this->budgetItem();
        $pdf  = $this->attachment('posted.pdf');
        $img  = $this->attachment('posted.png', 'image/png');

        $_POST = [
            '_wpnonce'                 => wp_create_nonce('eim_save_budget_item'),
            'budget_item_id'           => (string) $item,
            'label'                    => 'Files Item [EIM TEST]',
            'attachment_ids_submitted' => '1',
            'attachment_ids'           => [(string) $img, (string) $pdf],
        ];
        $this->runUntilRedirect(static fn() => (new BudgetItemsPage())->handleAction('save_budget_item'));
        $this->assertSame([$img, $pdf], FileAttachment::idsFor(FileAttachment::ENTITY_BUDGET_ITEM, $item), 'library form saves files in posted order');

        unset($_POST['attachment_ids_submitted'], $_POST['attachment_ids']);
        $this->runUntilRedirect(static fn() => (new BudgetItemsPage())->handleAction('save_budget_item'));
        $this->assertSame([$img, $pdf], FileAttachment::idsFor(FileAttachment::ENTITY_BUDGET_ITEM, $item), 'a form without the Files field leaves files alone');

        $_POST['attachment_ids_submitted'] = '1';
        $this->runUntilRedirect(static fn() => (new BudgetItemsPage())->handleAction('save_budget_item'));
        $this->assertSame([], FileAttachment::idsFor(FileAttachment::ENTITY_BUDGET_ITEM, $item), 'an empty Files field clears them');

        $event = $this->fx->event(['name' => 'Posted Files Event [EIM TEST]']);
        $_POST = [
            '_wpnonce'                 => wp_create_nonce('eim_save_event_note_' . $event),
            'event_id'                 => (string) $event,
            'note_event_id'            => (string) $event,
            'note_id'                  => '0',
            'note'                     => 'Posted files [EIM TEST]',
            'attachment_ids_submitted' => '1',
            'attachment_ids'           => [(string) $pdf],
        ];
        $this->runUntilRedirect(static fn() => (new EventNotesSection())->handleAction('save_event_note'));

        global $wpdb;
        $note = (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . DatabaseManager::eventNotesTable() . ' WHERE event_id = %d', $event));
        $this->assertTrue($note > 0, 'note created');
        $this->noteIds[] = $note;
        $this->assertSame([$pdf], FileAttachment::idsFor(FileAttachment::ENTITY_EVENT_NOTE, $note), 'note form saves files');
    }

    // -------------------------------------------------------------------------

    /** Runs an admin action handler, stopping at its wp_redirect() (handlers exit after redirecting). */
    private function runUntilRedirect(callable $handler): void
    {
        $stop = static fn(string $location): never => throw new RedirectIntercepted($location);
        add_filter('wp_redirect', $stop);
        try {
            $handler();
            throw new \RuntimeException('Handler did not redirect');
        } catch (RedirectIntercepted $redirect) {
            $this->assertFalse(str_contains($redirect->getMessage(), 'eim_error='), 'handler reported an error: ' . $redirect->getMessage());
        } finally {
            remove_filter('wp_redirect', $stop);
        }
    }

    private function budgetItem(): int
    {
        $item = BudgetItem::create(['label' => 'Files Item [EIM TEST]']);
        if ($item === null) {
            throw new \RuntimeException('Could not create budget item');
        }
        $this->budgetItemIds[] = $item->id;

        return $item->id;
    }

    /** A Media Library attachment record (no file on disk is needed). */
    private function attachment(string $filename, string $mime = 'application/pdf'): int
    {
        $id = wp_insert_attachment([
            'post_title'     => 'EIM TEST ' . $filename,
            'post_mime_type' => $mime,
            'post_status'    => 'inherit',
            'guid'           => 'https://eim-tests.invalid/' . $filename,
        ], 'eim-tests/' . $filename);

        if (!is_int($id) || $id <= 0) {
            throw new \RuntimeException('Could not create attachment');
        }
        $this->attachmentIds[] = $id;

        return $id;
    }

    private function linkCount(string $type, int $id): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . DatabaseManager::attachmentMapTable() . ' WHERE entity_type = %s AND entity_id = %d',
            $type,
            $id
        ));
    }
}

/** Thrown from the wp_redirect filter to stop an admin handler before it exits. */
final class RedirectIntercepted extends \RuntimeException
{
}
