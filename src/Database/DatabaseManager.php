<?php

declare(strict_types=1);

namespace EventsInviteManager\Database;

if (!defined('ABSPATH')) exit;

/**
 * Handles database interactions for the plugin.
 * All tables are prefixed with `eim_`.
 *
 * @package EventsInviteManager
 */

final class DatabaseManager
{
    /**
     * The current database schema version.
     */
    private const SCHEMA_VERSION = '53';

    /**
     * The database table names.
     */
    private const EVENTS_TABLE                           = 'eim_events';
    private const INVITEES_TABLE                         = 'eim_invitees';
    private const EVENT_INVITEES_TABLE                   = 'eim_event_invitees';
    private const LOCATIONS_TABLE                        = 'eim_locations';
    private const EVENT_LODGING_TABLE                    = 'eim_event_lodging';
    private const QR_CODES_TABLE                         = 'eim_qr_codes';
    private const INVITEE_CONNECTION_GROUPS_TABLE        = 'eim_invitee_connection_groups';
    private const INVITEE_CONNECTION_GROUP_MEMBERS_TABLE = 'eim_invitee_connection_group_members';
    private const INVITATION_GROUPS_TABLE                = 'eim_event_invitation_groups';
    private const INVITATION_GROUP_MEMBERS_TABLE         = 'eim_event_invitation_group_members';
    private const MENU_ITEMS_TABLE                       = 'eim_menu_items';
    private const EVENT_MENU_ITEMS_TABLE                 = 'eim_event_menu_items';
    private const BUDGET_PLANS_TABLE                     = 'eim_budget_plans';
    private const BUDGET_PLAN_EVENTS_TABLE               = 'eim_budget_plan_events';
    private const BUDGET_ITEMS_TABLE                     = 'eim_budget_items';
    private const BUDGET_LINE_ITEMS_TABLE                = 'eim_budget_line_items';
    private const NEWSLETTERS_TABLE                      = 'eim_newsletters';
    private const NEWSLETTER_EVENTS_TABLE                = 'eim_newsletter_events';
    private const NEWSLETTER_TAGS_TABLE                  = 'eim_newsletter_tags';
    private const NEWSLETTER_TAG_MAP_TABLE               = 'eim_newsletter_tag_map';
    private const VENDORS_TABLE                          = 'eim_vendors';
    private const CATEGORIES_TABLE                       = 'eim_categories';
    private const CATEGORY_MAP_TABLE                     = 'eim_category_map';
    private const GIFTS_TABLE                            = 'eim_gifts';
    private const GIFT_EVENTS_TABLE                      = 'eim_gift_events';
    private const GIFT_PURCHASES_TABLE                   = 'eim_gift_purchases';
    private const EVENT_MESSAGES_TABLE                   = 'eim_event_messages';
    private const REQUESTED_INVITEE_ADD_ONS_TABLE        = 'eim_requested_invitee_add_ons';
    private const EVENT_NOTES_TABLE                      = 'eim_event_notes';
    private const RSVP_ARRIVALS_TABLE                    = 'eim_rsvp_arrivals';
    private const RSVP_STAYS_TABLE                       = 'eim_rsvp_stays';
    private const ATTACHMENT_MAP_TABLE                   = 'eim_attachment_map';

    /**
     * Upgrades the database schema if necessary.
     *
     * @return void
     */
    public static function maybeUpgrade(): void
    {
        if (get_option('eim_db_version') === self::SCHEMA_VERSION) {
            return;
        }
        self::maybeTurnOffGuestRequests(); // before createTables(), which replaces the old default it looks for
        self::createTables();
        self::maybeMigrateBudgetLineItems();
        self::maybeBackfillMessageInvitationGroups();
        update_option('eim_db_version', self::SCHEMA_VERSION, false);
    }

    /**
     * Creates all database tables.
     *
     * @return void
     */
    public static function createTables(): void
    {
        global $wpdb;

        $charset = $wpdb->get_charset_collate();

        $eventsTable                = $wpdb->prefix . self::EVENTS_TABLE;
        $inviteesTable              = $wpdb->prefix . self::INVITEES_TABLE;
        $eventInviteesTable         = $wpdb->prefix . self::EVENT_INVITEES_TABLE;
        $locationsTable             = $wpdb->prefix . self::LOCATIONS_TABLE;
        $eventLodgingTable          = $wpdb->prefix . self::EVENT_LODGING_TABLE;
        $qrCodesTable               = $wpdb->prefix . self::QR_CODES_TABLE;
        $cgroupsTable               = $wpdb->prefix . self::INVITEE_CONNECTION_GROUPS_TABLE;
        $cgMembersTable             = $wpdb->prefix . self::INVITEE_CONNECTION_GROUP_MEMBERS_TABLE;
        $invGroupsTable             = $wpdb->prefix . self::INVITATION_GROUPS_TABLE;
        $invMembersTable            = $wpdb->prefix . self::INVITATION_GROUP_MEMBERS_TABLE;
        $menuItemsTable             = $wpdb->prefix . self::MENU_ITEMS_TABLE;
        $eventMenuItemsTable        = $wpdb->prefix . self::EVENT_MENU_ITEMS_TABLE;
        $budgetPlansTable           = $wpdb->prefix . self::BUDGET_PLANS_TABLE;
        $budgetPlanEventsTable      = $wpdb->prefix . self::BUDGET_PLAN_EVENTS_TABLE;
        $budgetItemsTable           = $wpdb->prefix . self::BUDGET_ITEMS_TABLE;
        $budgetLineItemsTable       = $wpdb->prefix . self::BUDGET_LINE_ITEMS_TABLE;
        $newslettersTable           = $wpdb->prefix . self::NEWSLETTERS_TABLE;
        $newsletterEventsTable      = $wpdb->prefix . self::NEWSLETTER_EVENTS_TABLE;
        $newsletterTagsTable        = $wpdb->prefix . self::NEWSLETTER_TAGS_TABLE;
        $newsletterTagMapTable      = $wpdb->prefix . self::NEWSLETTER_TAG_MAP_TABLE;
        $vendorsTable               = $wpdb->prefix . self::VENDORS_TABLE;
        $categoriesTable            = $wpdb->prefix . self::CATEGORIES_TABLE;
        $categoryMapTable           = $wpdb->prefix . self::CATEGORY_MAP_TABLE;
        $giftsTable                 = $wpdb->prefix . self::GIFTS_TABLE;
        $giftEventsTable            = $wpdb->prefix . self::GIFT_EVENTS_TABLE;
        $giftPurchasesTable         = $wpdb->prefix . self::GIFT_PURCHASES_TABLE;
        $eventMessagesTable              = $wpdb->prefix . self::EVENT_MESSAGES_TABLE;
        $requestedInviteeAddOnsTable     = $wpdb->prefix . self::REQUESTED_INVITEE_ADD_ONS_TABLE;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $sql = "CREATE TABLE {$eventsTable} (
                id                        BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                name                      VARCHAR(255)        NOT NULL,
                description               TEXT,
                invite_email_subject      VARCHAR(255)        NOT NULL DEFAULT '',
                invite_email_template     LONGTEXT,
                from_name                 VARCHAR(255)        NOT NULL DEFAULT '',
                from_email                VARCHAR(255)        NOT NULL DEFAULT '',
                rsvp_page_id              BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                rsvp_before_start_page_id BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                venue_id                  BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                start_datetime            DATETIME,
                end_datetime              DATETIME,
                timezone                  VARCHAR(64)         NOT NULL DEFAULT '',
                calendar_span_start_date  DATE                NULL DEFAULT NULL,
                calendar_span_end_date    DATE                NULL DEFAULT NULL,
                calendar_span_title       VARCHAR(255)        NOT NULL DEFAULT '',
                calendar_span_description TEXT,
                lodging_enabled           TINYINT(1)          NOT NULL DEFAULT 0,
                food_options_enabled      TINYINT(1)          NOT NULL DEFAULT 0,
                beverage_options_enabled  TINYINT(1)          NOT NULL DEFAULT 0,
                newsletter_page_id        BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                dashboard_page_id         BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                max_invitees              SMALLINT UNSIGNED   NULL DEFAULT NULL,
                rsvp_start_datetime       DATETIME            NULL DEFAULT NULL,
                rsvp_deadline             DATETIME            NULL DEFAULT NULL,
                rsvp_after_deadline_page_id BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                parent_event_id           BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                child_sort_order          INT                 NOT NULL DEFAULT 0,
                created_at                DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at                DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY parent_event_id (parent_event_id)
            ) ENGINE=InnoDB {$charset};
            CREATE TABLE {$inviteesTable} (
                id              BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                first_name      VARCHAR(100)        NOT NULL,
                last_name       VARCHAR(100)        NOT NULL,
                email           VARCHAR(255)        NOT NULL,
                phone           VARCHAR(40)         NOT NULL DEFAULT '',
                street_address  VARCHAR(255)        NOT NULL DEFAULT '',
                city            VARCHAR(100)        NOT NULL DEFAULT '',
                state           VARCHAR(50)         NOT NULL DEFAULT '',
                zip_code        VARCHAR(20)         NOT NULL DEFAULT '',
                image_attachment_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
                created_at      DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at      DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY email (email),
                KEY image_attachment_id (image_attachment_id)
            ) ENGINE=InnoDB {$charset};
            CREATE TABLE {$eventInviteesTable} (
                id              BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                event_id        BIGINT(20) UNSIGNED NOT NULL,
                invitee_id      BIGINT(20) UNSIGNED NOT NULL,
                created_at      DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at      DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY event_invitee (event_id, invitee_id),
                KEY event_id (event_id),
                KEY invitee_id (invitee_id)
            ) ENGINE=InnoDB {$charset};
            CREATE TABLE {$locationsTable} (
                id                   BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                name                 VARCHAR(255)        NOT NULL,
                street_address       VARCHAR(255)        NOT NULL DEFAULT '',
                city                 VARCHAR(100)        NOT NULL DEFAULT '',
                state                VARCHAR(50)         NOT NULL DEFAULT '',
                zip_code             VARCHAR(20)         NOT NULL DEFAULT '',
                is_other             TINYINT(1)          NOT NULL DEFAULT 0,
                has_lodging          TINYINT(1)          NOT NULL DEFAULT 0,
                booking_url          VARCHAR(500)        NOT NULL DEFAULT '',
                description          TEXT                NULL DEFAULT NULL,
                image_attachment_id  BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
                created_at           DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB {$charset};
            CREATE TABLE {$eventLodgingTable} (
                id          BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                event_id    BIGINT(20) UNSIGNED NOT NULL,
                location_id BIGINT(20) UNSIGNED NOT NULL,
                sort_order  INT                 NOT NULL DEFAULT 0,
                notes       TEXT                NULL DEFAULT NULL,
                created_at  DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY event_location (event_id, location_id),
                KEY event_id (event_id),
                KEY location_id (location_id)
            ) ENGINE=InnoDB {$charset};
            CREATE TABLE {$qrCodesTable} (
                id                BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                event_id          BIGINT(20) UNSIGNED NOT NULL,
                group_id          BIGINT(20) UNSIGNED NOT NULL,
                confirmation_code VARCHAR(16)         NOT NULL,
                qr_code_path      VARCHAR(500)        NOT NULL DEFAULT '',
                created_at        DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at        DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY confirmation_code (confirmation_code),
                UNIQUE KEY group_id (group_id),
                KEY event_id (event_id)
            ) ENGINE=InnoDB {$charset};
            CREATE TABLE {$cgroupsTable} (
                id         BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                name       VARCHAR(255)        NOT NULL DEFAULT '',
                type       VARCHAR(20)         NOT NULL DEFAULT 'custom',
                created_at DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY type (type)
            ) ENGINE=InnoDB {$charset};
            CREATE TABLE {$cgMembersTable} (
                id         BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                group_id   BIGINT(20) UNSIGNED NOT NULL,
                invitee_id BIGINT(20) UNSIGNED NOT NULL,
                role       VARCHAR(100)        NOT NULL DEFAULT '',
                sort_order INT                 NOT NULL DEFAULT 0,
                created_at DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY group_member (group_id, invitee_id),
                KEY group_id (group_id),
                KEY invitee_id (invitee_id)
            ) ENGINE=InnoDB {$charset};
            CREATE TABLE {$invGroupsTable} (
                id                    BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                event_id              BIGINT(20) UNSIGNED NOT NULL,
                primary_invitee_id    BIGINT(20) UNSIGNED NOT NULL,
                invite_sent_at        DATETIME,
                rsvp_notes            TEXT,
                rsvp_notes_updated_at DATETIME            NULL DEFAULT NULL,
                lodging_booked        TINYINT(1)          NOT NULL DEFAULT 0,
                lodging_booked_at     DATETIME            NULL DEFAULT NULL,
                lodging_notes         TEXT,
                inherited_from_group_id BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                allow_guest_requests  TINYINT(1)          NOT NULL DEFAULT 0,
                created_at            DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at            DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY event_inherited (event_id, inherited_from_group_id),
                KEY event_id (event_id),
                KEY primary_invitee_id (primary_invitee_id),
                KEY inherited_from_group_id (inherited_from_group_id)
            ) ENGINE=InnoDB {$charset};
            CREATE TABLE {$invMembersTable} (
                id                 BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                group_id           BIGINT(20) UNSIGNED NOT NULL,
                invitee_id         BIGINT(20) UNSIGNED NOT NULL,
                rsvp_status        VARCHAR(10)         NOT NULL DEFAULT 'pending',
                sort_order         INT                 NOT NULL DEFAULT 0,
                registered_at      DATETIME,
                food_option_id        BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                beverage_option_id    BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                dietary_notes         VARCHAR(500)        NOT NULL DEFAULT '',
                is_vegetarian         TINYINT(1)          NOT NULL DEFAULT 0,
                is_gluten_free        TINYINT(1)          NOT NULL DEFAULT 0,
                food_confirmed_at     DATETIME            NULL DEFAULT NULL,
                beverage_confirmed_at DATETIME            NULL DEFAULT NULL,
                lodging_id            BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                lodging_is_other      TINYINT(1)          NOT NULL DEFAULT 0,
                lodging_undisclosed   TINYINT(1)          NOT NULL DEFAULT 0,
                lodging_confirmed_at  DATETIME            NULL DEFAULT NULL,
                seat_assignment       VARCHAR(255)        NOT NULL DEFAULT '',
                created_at            DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at            DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY group_member (group_id, invitee_id),
                KEY group_id (group_id),
                KEY invitee_id (invitee_id),
                KEY rsvp_status (rsvp_status)
            ) ENGINE=InnoDB {$charset};
            CREATE TABLE {$menuItemsTable} (
                id          BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                type        VARCHAR(10)         NOT NULL DEFAULT 'food',
                label       VARCHAR(255)        NOT NULL DEFAULT '',
                description TEXT,
                price_cents INT UNSIGNED        NOT NULL DEFAULT 0,
                vendor_id   BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                sort_order  INT                 NOT NULL DEFAULT 0,
                is_active   TINYINT(1)          NOT NULL DEFAULT 1,
                created_at  DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at  DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY type (type),
                KEY vendor_id (vendor_id)
            ) ENGINE=InnoDB {$charset};
            CREATE TABLE {$eventMenuItemsTable} (
                id           BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                event_id     BIGINT(20) UNSIGNED NOT NULL,
                menu_item_id BIGINT(20) UNSIGNED NOT NULL,
                sort_order   INT                 NOT NULL DEFAULT 0,
                created_at   DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY event_menu_item (event_id, menu_item_id),
                KEY event_id (event_id),
                KEY menu_item_id (menu_item_id)
            ) ENGINE=InnoDB {$charset};
            CREATE TABLE {$budgetPlansTable} (
                id                  BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                name                VARCHAR(255)        NOT NULL DEFAULT '',
                description         TEXT,
                target_amount_cents INT UNSIGNED        NOT NULL DEFAULT 0,
                currency            VARCHAR(3)          NOT NULL DEFAULT 'USD',
                created_at          DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at          DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB {$charset};
            CREATE TABLE {$budgetPlanEventsTable} (
                id         BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                plan_id    BIGINT(20) UNSIGNED NOT NULL,
                event_id   BIGINT(20) UNSIGNED NOT NULL,
                created_at DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY plan_event (plan_id, event_id),
                KEY plan_id (plan_id),
                KEY event_id (event_id)
            ) ENGINE=InnoDB {$charset};
            CREATE TABLE {$budgetItemsTable} (
                id                   BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                label                VARCHAR(255)        NOT NULL DEFAULT '',
                vendor_id            BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                website_url          VARCHAR(2000)       NOT NULL DEFAULT '',
                notes                TEXT,
                image_attachment_id  BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
                unit_cost_cents      INT UNSIGNED        NOT NULL DEFAULT 0,
                source_type          VARCHAR(20)         NULL DEFAULT NULL,
                source_id            BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                created_at           DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at           DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY vendor_id (vendor_id)
            ) ENGINE=InnoDB {$charset};
            CREATE TABLE {$budgetLineItemsTable} (
                id                   BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                plan_id              BIGINT(20) UNSIGNED NOT NULL,
                global_item_id       BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                event_id             BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                vendor_id            BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                label                VARCHAR(255)        NOT NULL DEFAULT '',
                source_type          VARCHAR(20)         NULL DEFAULT NULL,
                source_id            BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                quantity             DECIMAL(10,2)       NOT NULL DEFAULT 1,
                quantity_mode        VARCHAR(15)         NOT NULL DEFAULT 'fixed',
                unit_cost_cents      INT UNSIGNED        NOT NULL DEFAULT 0,
                total_override_cents INT UNSIGNED        NULL DEFAULT NULL,
                paid_amount_cents    INT UNSIGNED        NOT NULL DEFAULT 0,
                website_url          VARCHAR(2000)       NOT NULL DEFAULT '',
                payment_deadline     DATETIME            NULL DEFAULT NULL,
                notes                TEXT,
                image_attachment_id  BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
                sort_order           INT                 NOT NULL DEFAULT 0,
                created_at           DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at           DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY plan_id (plan_id),
                KEY global_item_id (global_item_id),
                KEY event_id (event_id),
                KEY vendor_id (vendor_id)
            ) ENGINE=InnoDB {$charset};
            CREATE TABLE {$vendorsTable} (
                id             BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                company_name   VARCHAR(255)        NOT NULL DEFAULT '',
                contact_name   VARCHAR(255)        NOT NULL DEFAULT '',
                street_address VARCHAR(255)        NOT NULL DEFAULT '',
                city           VARCHAR(100)        NOT NULL DEFAULT '',
                state          VARCHAR(50)         NOT NULL DEFAULT '',
                zip_code       VARCHAR(20)         NOT NULL DEFAULT '',
                email          VARCHAR(255)        NOT NULL DEFAULT '',
                phone          VARCHAR(40)         NOT NULL DEFAULT '',
                website_url    VARCHAR(255)        NOT NULL DEFAULT '',
                notes          TEXT,
                created_at     DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at     DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB {$charset};
            CREATE TABLE {$newslettersTable} (
                id           BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                title        VARCHAR(255)        NOT NULL DEFAULT '',
                content      LONGTEXT,
                status       VARCHAR(10)         NOT NULL DEFAULT 'draft',
                publish_date DATETIME            NULL DEFAULT NULL,
                created_at   DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at   DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY status (status),
                KEY publish_date (publish_date)
            ) ENGINE=InnoDB {$charset};
            CREATE TABLE {$newsletterEventsTable} (
                id            BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                newsletter_id BIGINT(20) UNSIGNED NOT NULL,
                event_id      BIGINT(20) UNSIGNED NOT NULL,
                created_at    DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY newsletter_event (newsletter_id, event_id),
                KEY newsletter_id (newsletter_id),
                KEY event_id (event_id)
            ) ENGINE=InnoDB {$charset};
            CREATE TABLE {$newsletterTagsTable} (
                id         BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                name       VARCHAR(255)        NOT NULL DEFAULT '',
                slug       VARCHAR(255)        NOT NULL DEFAULT '',
                created_at DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY slug (slug)
            ) ENGINE=InnoDB {$charset};
            CREATE TABLE {$newsletterTagMapTable} (
                id            BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                newsletter_id BIGINT(20) UNSIGNED NOT NULL,
                tag_id        BIGINT(20) UNSIGNED NOT NULL,
                created_at    DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY newsletter_tag (newsletter_id, tag_id),
                KEY newsletter_id (newsletter_id),
                KEY tag_id (tag_id)
            ) ENGINE=InnoDB {$charset};
            CREATE TABLE {$categoriesTable} (
                id         BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                name       VARCHAR(255)        NOT NULL DEFAULT '',
                slug       VARCHAR(255)        NOT NULL DEFAULT '',
                parent_id  BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                created_at DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY slug (slug),
                KEY parent_id (parent_id)
            ) ENGINE=InnoDB {$charset};
            CREATE TABLE {$categoryMapTable} (
                id          BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                category_id BIGINT(20) UNSIGNED NOT NULL,
                entity_type VARCHAR(50)         NOT NULL,
                entity_id   BIGINT(20) UNSIGNED NOT NULL,
                created_at  DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY category_entity (category_id, entity_type, entity_id),
                KEY entity_lookup (entity_type, entity_id),
                KEY category_id (category_id)
            ) ENGINE=InnoDB {$charset};
            CREATE TABLE {$giftsTable} (
                id          BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                name        VARCHAR(255)        NOT NULL DEFAULT '',
                description TEXT,
                price_cents INT UNSIGNED        NOT NULL DEFAULT 0,
                website_url VARCHAR(500)        NOT NULL DEFAULT '',
                image_attachment_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
                created_at  DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at  DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY image_attachment_id (image_attachment_id)
            ) ENGINE=InnoDB {$charset};
            CREATE TABLE {$giftEventsTable} (
                id         BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                gift_id    BIGINT(20) UNSIGNED NOT NULL,
                event_id   BIGINT(20) UNSIGNED NOT NULL,
                created_at DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY gift_event (gift_id, event_id),
                KEY gift_id (gift_id),
                KEY event_id (event_id)
            ) ENGINE=InnoDB {$charset};
            CREATE TABLE {$giftPurchasesTable} (
                id                     BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                gift_id                BIGINT(20) UNSIGNED NOT NULL,
                event_id               BIGINT(20) UNSIGNED NOT NULL,
                is_purchased           TINYINT(1)          NOT NULL DEFAULT 0,
                purchased_at           DATETIME            NULL DEFAULT NULL,
                purchased_by_group_id  BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                purchased_by_invitee_id BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                created_at             DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at             DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY gift_event_purchase (gift_id, event_id),
                KEY gift_id (gift_id),
                KEY event_id (event_id),
                KEY purchased_by_group_id (purchased_by_group_id),
                KEY purchased_by_invitee_id (purchased_by_invitee_id)
            ) ENGINE=InnoDB {$charset};
            CREATE TABLE {$eventMessagesTable} (
                id                  BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                event_id            BIGINT(20) UNSIGNED NOT NULL,
                connection_group_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
                invitation_group_id BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                message             TEXT                NOT NULL,
                is_read             TINYINT(1)          NOT NULL DEFAULT 0,
                is_admin_reply      TINYINT(1)          NOT NULL DEFAULT 0,
                created_at          DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY event_id (event_id),
                KEY connection_group_id (connection_group_id),
                KEY event_group (event_id, connection_group_id),
                KEY event_invitation_group (event_id, invitation_group_id)
            ) ENGINE=InnoDB {$charset};";

        $sql .= "CREATE TABLE {$requestedInviteeAddOnsTable} (
                id                   BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                connection_group_id  BIGINT(20) UNSIGNED NOT NULL,
                event_id             BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                invitation_group_id  BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                first_name           VARCHAR(100)        NOT NULL,
                last_name            VARCHAR(100)        NOT NULL,
                email                VARCHAR(255)        NOT NULL,
                phone                VARCHAR(40)         NOT NULL DEFAULT '',
                street_address       VARCHAR(255)        NOT NULL DEFAULT '',
                city                 VARCHAR(100)        NOT NULL DEFAULT '',
                state                VARCHAR(50)         NOT NULL DEFAULT '',
                zip_code             VARCHAR(20)         NOT NULL DEFAULT '',
                image_attachment_id  BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
                notes                TEXT,
                answers              LONGTEXT            NULL DEFAULT NULL,
                status               VARCHAR(10)         NOT NULL DEFAULT 'pending',
                approved_invitee_id  BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                reviewed_at          DATETIME            NULL DEFAULT NULL,
                created_at           DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at           DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY connection_group_id (connection_group_id),
                KEY event_id (event_id),
                KEY invitation_group_id (invitation_group_id),
                KEY status (status)
            ) ENGINE=InnoDB {$charset};";

        $sql .= self::eventNotesTableSql();
        $sql .= self::rsvpArrivalsTableSql();
        $sql .= self::rsvpStaysTableSql();
        $sql .= self::attachmentMapTableSql();

        dbDelta($sql);
    }

    /**
     * CREATE TABLE statement for event notes (schema v47). Shared by
     * createTables() and EventNote::maybeCreateTable().
     *
     * Admin-only planning notes about an event. event_id is the event the note
     * is about (a master event or one of its children). Timestamps are UTC.
     * Categories use eim_category_map with entity_type 'event_note'.
     *
     * @return string
     */
    public static function eventNotesTableSql(): string
    {
        global $wpdb;

        $table   = self::eventNotesTable();
        $charset = $wpdb->get_charset_collate();

        return "CREATE TABLE {$table} (
                id         BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                event_id   BIGINT(20) UNSIGNED NOT NULL,
                note       TEXT                NOT NULL,
                created_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
                created_at DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY event_id (event_id),
                KEY created_at (created_at)
            ) ENGINE=InnoDB {$charset};";
    }

    /**
     * CREATE TABLE statement for anticipated arrivals (schema v48). Shared by
     * createTables() and maybeCreateRsvpArrivalsTable().
     *
     * One optional row per person per parent invitation: when that person
     * expects to first arrive for the event family (the wedding weekend), not
     * for any single event. event_id is the family's root (parent or
     * standalone) event and invitation_group_id is that event's invitation
     * group, so the answer is shared by the parent and every child event but
     * never leaks into an unrelated invitation.
     *
     * - No row: the guest hasn't answered (the field is optional).
     * - is_unknown = 1: the guest said they don't know yet (date/time NULL).
     * - arrival_date set, arrival_time NULL: date known, time unknown.
     * - Both set: date and local time in `timezone` (the event's zone when saved).
     *
     * @return string
     */
    public static function rsvpArrivalsTableSql(): string
    {
        global $wpdb;

        $table   = self::rsvpArrivalsTable();
        $charset = $wpdb->get_charset_collate();

        return "CREATE TABLE {$table} (
                id                  BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                event_id            BIGINT(20) UNSIGNED NOT NULL,
                invitation_group_id BIGINT(20) UNSIGNED NOT NULL,
                invitee_id          BIGINT(20) UNSIGNED NOT NULL,
                arrival_date        DATE                NULL DEFAULT NULL,
                arrival_time        TIME                NULL DEFAULT NULL,
                is_unknown          TINYINT(1)          NOT NULL DEFAULT 0,
                timezone            VARCHAR(64)         NOT NULL DEFAULT '',
                created_at          DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at          DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY group_invitee (invitation_group_id, invitee_id),
                KEY event_id (event_id),
                KEY invitee_id (invitee_id)
            ) ENGINE=InnoDB {$charset};";
    }

    /**
     * CREATE TABLE statement for per-person stays (schema v49). Shared by
     * createTables() and maybeCreateRsvpStaysTable().
     *
     * Where each person attending anything in a parent invitation's event
     * family will stay, chosen from the lodging options of the family's
     * lodging event (`lodging_event_id`, normally the parent). Like arrivals,
     * one row per person per root invitation group. People can share one
     * choice or choose individually.
     *
     * choice: 'lodging' (lodging_id is an eim_event_lodging row), 'other'
     * (details describes it) or 'undisclosed'.
     *
     * @return string
     */
    public static function rsvpStaysTableSql(): string
    {
        global $wpdb;

        $table   = self::rsvpStaysTable();
        $charset = $wpdb->get_charset_collate();

        return "CREATE TABLE {$table} (
                id                  BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                event_id            BIGINT(20) UNSIGNED NOT NULL,
                invitation_group_id BIGINT(20) UNSIGNED NOT NULL,
                invitee_id          BIGINT(20) UNSIGNED NOT NULL,
                lodging_event_id    BIGINT(20) UNSIGNED NOT NULL,
                choice              VARCHAR(12)         NOT NULL DEFAULT 'lodging',
                lodging_id          BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                details             VARCHAR(500)        NOT NULL DEFAULT '',
                created_at          DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at          DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY group_invitee (invitation_group_id, invitee_id),
                KEY event_id (event_id),
                KEY invitee_id (invitee_id)
            ) ENGINE=InnoDB {$charset};";
    }

    /**
     * CREATE TABLE statement for file attachments (schema v50). Shared by
     * createTables() and maybeCreateAttachmentMapTable().
     *
     * Links plugin records to WordPress Media Library attachments of any type
     * (invoices, estimates, contracts, receipts, extra photos), the same
     * entity_type / entity_id pattern as eim_category_map. Entity types are the
     * FileAttachment::ENTITY_* constants: 'budget_item' (a global budget item,
     * so every plan using it sees the files) and 'event_note'. sort_order keeps
     * the order the admin arranged the files in. Only the link is stored — the
     * Media Library owns the file.
     *
     * @return string
     */
    public static function attachmentMapTableSql(): string
    {
        global $wpdb;

        $table   = self::attachmentMapTable();
        $charset = $wpdb->get_charset_collate();

        return "CREATE TABLE {$table} (
                id            BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                entity_type   VARCHAR(50)         NOT NULL,
                entity_id     BIGINT(20) UNSIGNED NOT NULL,
                attachment_id BIGINT(20) UNSIGNED NOT NULL,
                sort_order    INT                 NOT NULL DEFAULT 0,
                created_at    DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY entity_attachment (entity_type, entity_id, attachment_id),
                KEY entity_lookup (entity_type, entity_id),
                KEY attachment_id (attachment_id)
            ) ENGINE=InnoDB {$charset};";
    }

    /**
     * Creates the file attachments table on its own, idempotently
     * (see maybeCreateRsvpArrivalsTable()).
     *
     * @return void
     */
    public static function maybeCreateAttachmentMapTable(): void
    {
        global $wpdb;

        static $checked = false;

        if ($checked) {
            return;
        }

        $checked = true;
        $table   = self::attachmentMapTable();

        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table) {
            return;
        }

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta(self::attachmentMapTableSql());
    }

    /**
     * Creates the stays table on its own, idempotently (see maybeCreateRsvpArrivalsTable()).
     *
     * @return void
     */
    public static function maybeCreateRsvpStaysTable(): void
    {
        global $wpdb;

        static $checked = false;

        if ($checked) {
            return;
        }

        $checked = true;
        $table   = self::rsvpStaysTable();

        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table) {
            return;
        }

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta(self::rsvpStaysTableSql());
    }

    /**
     * Creates the arrivals table on its own, idempotently. Called by the
     * feature's model before use so a silent dbDelta failure during an upgrade
     * can't leave guests unable to save their RSVP.
     *
     * @return void
     */
    public static function maybeCreateRsvpArrivalsTable(): void
    {
        global $wpdb;

        static $checked = false;

        if ($checked) {
            return;
        }

        $checked = true;
        $table   = self::rsvpArrivalsTable();

        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table) {
            return;
        }

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta(self::rsvpArrivalsTableSql());
    }

    /**
     * Additional guest requests became opt-in with schema v53. In v52 every
     * invitation could send them, so all are switched off once, and the
     * admin chooses who can. The column's old default marks a v52 table.
     *
     * @return void
     */
    private static function maybeTurnOffGuestRequests(): void
    {
        global $wpdb;

        $table = self::invitationGroupsTable();

        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
            return;
        }

        $column = $wpdb->get_row($wpdb->prepare("SHOW COLUMNS FROM {$table} LIKE %s", 'allow_guest_requests')); // phpcs:ignore

        if ($column === null || (string) $column->Default !== '1') {
            return;
        }

        // Rows first: if this stops halfway, the old default is still there and it runs again.
        if ($wpdb->query("UPDATE {$table} SET allow_guest_requests = 0, updated_at = updated_at") !== false) { // phpcs:ignore
            $wpdb->query("ALTER TABLE {$table} ALTER COLUMN allow_guest_requests SET DEFAULT 0"); // phpcs:ignore
        }
    }

    /**
     * Repeatable migration (schema v48): threads messages by invitation group,
     * and gives connection_group_id a default of 0.
     *
     * Messages used to be threaded by event + connection group only, which
     * left invitees without a connection group unable to message at all. New
     * messages also record the parent invitation group. Existing rows get it
     * here when it can be determined unambiguously: exactly one invitation
     * group of the message's event resolves to the message's connection group
     * (ConnectionGroup::forInvitationGroup(), the rule the guest API used when
     * the message was written).
     *
     * Rows that stay NULL (ambiguous or orphaned) keep working through the
     * legacy connection-group thread lookup in EventMessage. Only NULL rows
     * are touched, so running it again changes nothing.
     *
     * @return void
     */
    public static function maybeBackfillMessageInvitationGroups(): void
    {
        global $wpdb;

        $table = self::eventMessagesTable();

        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
            return;
        }

        $column = $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM {$table} LIKE %s", 'invitation_group_id')); // phpcs:ignore
        if ($column === null) {
            return;
        }

        // dbDelta only compares quoted defaults, so set this one explicitly:
        // individual invitations (no connection group) store 0.
        $cgColumn = $wpdb->get_row($wpdb->prepare("SHOW COLUMNS FROM {$table} LIKE %s", 'connection_group_id')); // phpcs:ignore
        if ($cgColumn !== null && $cgColumn->Default === null) {
            $wpdb->query("ALTER TABLE {$table} ALTER COLUMN connection_group_id SET DEFAULT 0"); // phpcs:ignore
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $pairs = $wpdb->get_results(
            "SELECT DISTINCT event_id, connection_group_id FROM {$table}
             WHERE invitation_group_id IS NULL AND connection_group_id > 0"
        );

        foreach ($pairs ?? [] as $pair) {
            $eventId           = (int) $pair->event_id;
            $connectionGroupId = (int) $pair->connection_group_id;
            $matches           = [];

            foreach (\EventsInviteManager\Models\InvitationGroup::forEvent($eventId) as $group) {
                if (\EventsInviteManager\Models\ConnectionGroup::forInvitationGroup($group)?->id === $connectionGroupId) {
                    $matches[] = $group->id;
                }
            }

            if (count($matches) !== 1) {
                continue;
            }

            $wpdb->query($wpdb->prepare(
                "UPDATE {$table} SET invitation_group_id = %d
                 WHERE invitation_group_id IS NULL AND event_id = %d AND connection_group_id = %d", // phpcs:ignore
                $matches[0],
                $eventId,
                $connectionGroupId
            ));
        }
    }

    /** @return string Fully-qualified events table name. */
    public static function eventsTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::EVENTS_TABLE;
    }

    /** @return string Fully-qualified invitees table name. */
    public static function inviteesTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::INVITEES_TABLE;
    }

    /** @return string Fully-qualified event-invitee membership table name. */
    public static function eventInviteesTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::EVENT_INVITEES_TABLE;
    }

    /** @return string Fully-qualified locations catalogue table name. */
    public static function locationsTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::LOCATIONS_TABLE;
    }

    /** @return string Fully-qualified event-lodging pivot table name. */
    public static function eventLodgingTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::EVENT_LODGING_TABLE;
    }

    /** @return string Fully-qualified QR codes table name. */
    public static function qrCodesTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::QR_CODES_TABLE;
    }

    /** @return string Fully-qualified global connection groups table name. */
    public static function inviteeConnectionGroupsTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::INVITEE_CONNECTION_GROUPS_TABLE;
    }

    /** @return string Fully-qualified global connection group members table name. */
    public static function inviteeConnectionGroupMembersTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::INVITEE_CONNECTION_GROUP_MEMBERS_TABLE;
    }

    /** @return string Fully-qualified event invitation groups table name. */
    public static function invitationGroupsTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::INVITATION_GROUPS_TABLE;
    }

    /** @return string Fully-qualified event invitation group members table name. */
    public static function invitationGroupMembersTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::INVITATION_GROUP_MEMBERS_TABLE;
    }

    /** @return string Fully-qualified global menu items table name. */
    public static function menuItemsTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::MENU_ITEMS_TABLE;
    }

    /** @return string Fully-qualified event-menu-items pivot table name. */
    public static function eventMenuItemsTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::EVENT_MENU_ITEMS_TABLE;
    }

    /** @return string Fully-qualified budget plans table name. */
    public static function budgetPlansTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::BUDGET_PLANS_TABLE;
    }

    /** @return string Fully-qualified budget plan events pivot table name. */
    public static function budgetPlanEventsTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::BUDGET_PLAN_EVENTS_TABLE;
    }

    /** @return string Fully-qualified global budget items library table name. */
    public static function budgetItemsTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::BUDGET_ITEMS_TABLE;
    }

    /** @return string Fully-qualified budget line items (plan-usage) table name. */
    public static function budgetLineItemsTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::BUDGET_LINE_ITEMS_TABLE;
    }

    /**
     * One-time migration: promotes the inline label/vendor/cost columns on
     * eim_budget_line_items into the new eim_budget_items global library table,
     * then back-fills global_item_id on every existing row.
     *
     * Safe to call multiple times — rows that already have global_item_id set
     * are skipped.
     */
    public static function maybeMigrateBudgetLineItems(): void
    {
        global $wpdb;

        $lineTable   = $wpdb->prefix . self::BUDGET_LINE_ITEMS_TABLE;
        $globalTable = $wpdb->prefix . self::BUDGET_ITEMS_TABLE;

        // Only migrate rows that don't yet have a global_item_id.
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results("SELECT * FROM {$lineTable} WHERE global_item_id IS NULL ORDER BY id ASC");

        if (empty($rows)) {
            return;
        }

        foreach ($rows as $row) {
            $wpdb->insert($globalTable, [
                'label'               => $row->label               ?? '',
                'vendor_id'           => isset($row->vendor_id) && $row->vendor_id ? (int) $row->vendor_id : null,
                'website_url'         => $row->website_url         ?? '',
                'notes'               => $row->notes               ?? '',
                'image_attachment_id' => (int) ($row->image_attachment_id ?? 0),
                'unit_cost_cents'     => (int) ($row->unit_cost_cents     ?? 0),
                'source_type'         => $row->source_type         ?? null,
                'source_id'           => isset($row->source_id) && $row->source_id ? (int) $row->source_id : null,
                'created_at'          => $row->created_at          ?? current_time('mysql'),
                'updated_at'          => $row->updated_at          ?? current_time('mysql'),
            ]);

            $globalItemId = (int) $wpdb->insert_id;
            if ($globalItemId > 0) {
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $wpdb->update($lineTable, ['global_item_id' => $globalItemId], ['id' => (int) $row->id]);
            }
        }
    }

    /** @return string Fully-qualified newsletters table name. */
    public static function newslettersTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::NEWSLETTERS_TABLE;
    }

    /** @return string Fully-qualified newsletter-events pivot table name. */
    public static function newsletterEventsTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::NEWSLETTER_EVENTS_TABLE;
    }

    /** @return string Fully-qualified newsletter tags table name. */
    public static function newsletterTagsTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::NEWSLETTER_TAGS_TABLE;
    }

    /** @return string Fully-qualified newsletter-tag pivot table name. */
    public static function newsletterTagMapTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::NEWSLETTER_TAG_MAP_TABLE;
    }

    /** @return string Fully-qualified vendors table name. */
    public static function vendorsTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::VENDORS_TABLE;
    }

    /** @return string Fully-qualified unified categories table name. */
    public static function categoriesTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::CATEGORIES_TABLE;
    }

    /** @return string Fully-qualified category–entity pivot table name. */
    public static function categoryMapTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::CATEGORY_MAP_TABLE;
    }

    /** @return string Fully-qualified gifts library table name. */
    public static function giftsTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::GIFTS_TABLE;
    }

    /** @return string Fully-qualified gift–event pivot table name. */
    public static function giftEventsTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::GIFT_EVENTS_TABLE;
    }

    /** @return string Fully-qualified gift purchase tracking table name. */
    public static function giftPurchasesTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::GIFT_PURCHASES_TABLE;
    }

    /** @return string Fully-qualified event messages table name. */
    public static function eventMessagesTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::EVENT_MESSAGES_TABLE;
    }

    /** @return string Fully-qualified requested invitee add-ons table name. */
    public static function requestedInviteeAddOnsTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::REQUESTED_INVITEE_ADD_ONS_TABLE;
    }

    /** @return string Fully-qualified event notes table name. */
    public static function eventNotesTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::EVENT_NOTES_TABLE;
    }

    /** @return string Fully-qualified anticipated arrivals table name. */
    public static function rsvpArrivalsTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::RSVP_ARRIVALS_TABLE;
    }

    /** @return string Fully-qualified per-person stays table name. */
    public static function rsvpStaysTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::RSVP_STAYS_TABLE;
    }

    /** @return string Fully-qualified file attachments (entity → Media Library) table name. */
    public static function attachmentMapTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::ATTACHMENT_MAP_TABLE;
    }
}
