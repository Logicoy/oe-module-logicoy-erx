--
--  Schema changes up to 1.0.11, one guarded section per change. Manage
--  Modules runs this file from its Upgrade SQL button. A section is skipped
--  where its table or column already exists, so the file is safe to repeat.
--
--  The first two sections were already part of install.sql in 1.0.9; the
--  held-draft table at the end is the one 1.0.11 adds.
--
--  license  https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
--

-- --------------------------------------------------------------------------
--  The pharmacy each draft was saved with, by name.
--
--  The backend's draft listing does not return the pharmacy, and the
--  sent-prescription record never had it, so the screen could only say "the
--  pharmacy" when asking to send or cancel. This remembers the pharmacy the
--  prescriber picked, keyed on the LogiCoy medication uuid, which the
--  medication keeps from draft through send. One row per medication; a save
--  upserts it, so a replayed save is harmless.
--

#IfNotTable logicoy_erx_rx_pharmacy
CREATE TABLE `logicoy_erx_rx_pharmacy` (
    `erx_medication_uuid`  VARCHAR(64) NOT NULL,
    `pharmacy_org_id`      VARCHAR(64) NOT NULL DEFAULT '',
    -- Display only, as chosen from the directory search when the draft was
    -- saved. Never sent anywhere; the backend routes on the org id it holds.
    `pharmacy_name`        VARCHAR(255) NOT NULL DEFAULT '',
    `created_at`           DATETIME NULL DEFAULT NULL,
    `updated_at`           DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (`erx_medication_uuid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
#EndIf

-- --------------------------------------------------------------------------
--  The fill indicator asked for after each send.
--
--  Right after a prescription is sent, the module asks the backend
--  (/rx-change-fill-indicator) to have the pharmacy report its dispensing
--  events back, as RX_FILL notifications. These columns remember which
--  indicator code was asked for and whether the request was queued, set at
--  the backend, or refused, so the sent prescription can say why no pharmacy
--  status ever arrived. Codes only; no prescription content.
--

#IfMissingColumn logicoy_erx_prescription fill_indicator
ALTER TABLE `logicoy_erx_prescription`
    ADD COLUMN `fill_indicator` VARCHAR(2) NULL DEFAULT NULL AFTER `fill_status`;
#EndIf

#IfMissingColumn logicoy_erx_prescription fill_indicator_status
ALTER TABLE `logicoy_erx_prescription`
    ADD COLUMN `fill_indicator_status` VARCHAR(16) NULL DEFAULT NULL AFTER `fill_indicator`;
#EndIf

#IfMissingColumn logicoy_erx_prescription fill_indicator_detail
ALTER TABLE `logicoy_erx_prescription`
    ADD COLUMN `fill_indicator_detail` VARCHAR(500) NULL DEFAULT NULL AFTER `fill_indicator_status`;
#EndIf

-- --------------------------------------------------------------------------
--  Drafts saved without a pharmacy.
--
--  The LogiCoy backend refuses a draft that names no pharmacy
--  (/v1/prescription/draft/add: "Selected pharmacy Org ID is mandatory"), so a
--  prescription saved before the pharmacy is known is held here instead. It is
--  created at LogiCoy the moment a pharmacy is chosen, on send or when the
--  draft is edited, and the row then remembers the medication uuid it became.
--
--  The rows hold prescription content for a patient, like OpenEMR's own
--  prescriptions table, and are read only by the prescriber who saved them.
--

#IfNotTable logicoy_erx_held_draft
CREATE TABLE `logicoy_erx_held_draft` (
    `id`                   BIGINT NOT NULL AUTO_INCREMENT,
    -- This module's own id for the draft ("held-" and 32 hex digits), so the
    -- screen can never mistake it for a LogiCoy medication uuid.
    `draft_uuid`           VARCHAR(64) NOT NULL,
    `pid`                  BIGINT NOT NULL,
    `facility_id`          INT NOT NULL DEFAULT 0,
    `provider_user_id`     INT NOT NULL DEFAULT 0,
    -- held | promoting | promoted
    `status`               VARCHAR(16) NOT NULL DEFAULT 'held',
    `ndc_number`           VARCHAR(20) NOT NULL DEFAULT '',
    `drug_name`            VARCHAR(255) NOT NULL DEFAULT '',
    `sig`                  VARCHAR(1000) NOT NULL DEFAULT '',
    `quantity`             VARCHAR(32) NOT NULL DEFAULT '',
    `days_supply`          INT NOT NULL DEFAULT 0,
    `refills`              INT NOT NULL DEFAULT 0,
    `effective_date`       DATE NULL DEFAULT NULL,
    `notes`                VARCHAR(255) NOT NULL DEFAULT '',
    `substitution_allowed` TINYINT(1) NOT NULL DEFAULT 0,
    `rx_drug_type`         VARCHAR(8) NOT NULL DEFAULT '1',
    -- Set once the draft exists at LogiCoy. A replayed send or save finds it
    -- here and never creates a second draft.
    `erx_medication_uuid`  VARCHAR(64) NULL DEFAULT NULL,
    `claim_token`          VARCHAR(32) NULL DEFAULT NULL,
    `claimed_at`           DATETIME NULL DEFAULT NULL,
    `created_at`           DATETIME NULL DEFAULT NULL,
    `updated_at`           DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_draft` (`draft_uuid`),
    KEY `idx_patient` (`pid`, `facility_id`, `provider_user_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
#EndIf
