<?php

namespace SITC\Sinchimport\Model\Import;

use Magento\Framework\App\ResourceConnection;
use SITC\Sinchimport\Helper\Data;
use SITC\Sinchimport\Helper\Download;
use Symfony\Component\Console\Output\ConsoleOutput;

class Bundles extends AbstractImportSection
{
    const LOG_PREFIX = "Bundles: ";
    const LOG_FILENAME = "bundles";

    private string $bundleTable;
    private string $bundleGroupTable;
    private string $bundleItemsTable;
    private string $bundleItemsProductTable;
    // Mapping tables
    private string $bundleMappingTable;
    private string $bundleItemsMappingTable;
    private string $bundleItemsProductMappingTable;

    public function __construct(
        ResourceConnection    $resourceConn,
        ConsoleOutput         $output,
        Download              $downloadHelper,
        private readonly Data $dataHelper,
    )
    {
        parent::__construct($resourceConn, $output, $downloadHelper);
        $this->bundleTable = $this->getTableName('sinch_bundles');
        $this->bundleGroupTable = $this->getTableName('sinch_bundle_groups');
        $this->bundleItemsTable = $this->getTableName('sinch_bundle_items');
        $this->bundleItemsProductTable = $this->getTableName('sinch_bundle_items_products');

        $this->bundleMappingTable = $this->getTableName('sinch_bundle_mapping');
        // Category doesn't need a mapping table, that should be pretty simple with the existing tables
        // Groups doesn't need a mapping table either
        $this->bundleItemsMappingTable = $this->getTableName('sinch_bundle_items_mapping');
        $this->bundleItemsProductMappingTable = $this->getTableName('sinch_bundle_items_product_mapping');
    }

    public function parse(): void
    {
        $this->createTablesIfRequired();

        $bundleFile = $this->dlHelper->getSavePath(Download::FILE_BUNDLES);
        $bundleItemFile = $this->dlHelper->getSavePath(Download::FILE_BUNDLE_ITEMS);
        $bundleItemProdFile = $this->dlHelper->getSavePath(Download::FILE_BUNDLE_ITEMS_PRODUCTS);
        $bundleGroupFile = $this->dlHelper->getSavePath(Download::FILE_BUNDLE_GROUPS);

        $this->startTimingStep('Clear import tables');
        $this->getConnection()->query("DELETE FROM {$this->bundleTable}");
        $this->getConnection()->query("DELETE FROM {$this->bundleGroupTable}");
        $this->getConnection()->query("DELETE FROM {$this->bundleItemsTable}");
        $this->getConnection()->query("DELETE FROM {$this->bundleItemsProductTable}");
        $this->endTimingStep();

        $this->startTimingStep('Load Data');
        // Bundles themselves
        // ID|Name|Description|Price|Sku|IsActive
        // We have a special condition for price as we want NULL values inserted instead of empty fields
        $this->getConnection()->query(
            "LOAD DATA LOCAL INFILE '{$bundleFile}'
                INTO TABLE {$this->bundleTable}
                FIELDS TERMINATED BY '|'
                OPTIONALLY ENCLOSED BY '\"'
                LINES TERMINATED BY \"\r\n\"
                IGNORE 1 LINES
                (sinch_id, name, description, @price, sku, @isActive)
                SET price = IF(CHAR_LENGTH(TRIM(@price)) = 0, NULL, @price),
                    is_active = IF(UPPER(TRIM(@isActive)) = 'FALSE', 0, 1)"
        );

        // Bundle Groups
        // BundleID|AccountGroupID
        $this->getConnection()->query(
            "LOAD DATA LOCAL INFILE '{$bundleGroupFile}'
                INTO TABLE {$this->bundleGroupTable}
                FIELDS TERMINATED BY '|'
                OPTIONALLY ENCLOSED BY '\"'
                LINES TERMINATED BY \"\r\n\"
                IGNORE 1 LINES
                (sinch_bundle_id, sinch_account_group)"
        );

        // Bundle Items
        // ID|BundleID|Title|InputType|Required|Order
        $this->getConnection()->query(
            "LOAD DATA LOCAL INFILE '{$bundleItemFile}'
                INTO TABLE {$this->bundleItemsTable}
                FIELDS TERMINATED BY '|'
                OPTIONALLY ENCLOSED BY '\"'
                LINES TERMINATED BY \"\r\n\"
                IGNORE 1 LINES
                (sinch_item_id, sinch_bundle_id, title, input_type, @required, position)
                SET required = IF(UPPER(TRIM(@required)) = 'TRUE', 1, 0)"
        );

        // Bundle Item Products
        // BundleItemID|ProductID|ServiceID|Quantity|Order|IsDefault|PriceOverride
        // Each row carries either a ProductID or a ServiceID, never both. Services aren't processed by this
        // import yet, so service rows (which load with a product id of 0) are dropped just after loading.
        // REPLACE is used so several service rows on the same item don't collide on that 0-valued primary
        // key and abort the load before we get the chance to remove them
        $this->getConnection()->query(
            "LOAD DATA LOCAL INFILE '{$bundleItemProdFile}'
                REPLACE INTO TABLE {$this->bundleItemsProductTable}
                FIELDS TERMINATED BY '|'
                OPTIONALLY ENCLOSED BY '\"'
                LINES TERMINATED BY \"\r\n\"
                IGNORE 1 LINES
                (sinch_item_id, sinch_product_id, @serviceId, qty, position, @isDefault, @priceOverride)
                SET sinch_service_id = NULLIF(TRIM(@serviceId), ''),
                    is_default = IF(UPPER(TRIM(@isDefault)) = 'TRUE', 1, 0),
                    price_override = NULLIF(TRIM(@priceOverride), '')"
        );

        // Drop the service-only rows now that the file is loaded (services aren't handled yet)
        $skippedServiceRows = (int)$this->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM {$this->bundleItemsProductTable} WHERE sinch_service_id IS NOT NULL"
        );
        if ($skippedServiceRows > 0) {
            $this->getConnection()->query(
                "DELETE FROM {$this->bundleItemsProductTable} WHERE sinch_service_id IS NOT NULL"
            );
            $this->logger->info(
                "Ignoring {$skippedServiceRows} bundle item product row(s) which reference a service, as services are not currently processed"
            );
        }
        $this->endTimingStep();


        // Begin actual processing
        $catalog_product_entity = $this->getTableName('catalog_product_entity');
        $catalog_product_entity_int = $this->getTableName('catalog_product_entity_int');
        $catalog_product_entity_text = $this->getTableName('catalog_product_entity_text');
        $catalog_product_entity_varchar = $this->getTableName('catalog_product_entity_varchar');
        $catalog_product_entity_decimal = $this->getTableName('catalog_product_entity_decimal');
        $catalog_product_bundle_option = $this->getTableName('catalog_product_bundle_option');
        $catalog_product_bundle_selection = $this->getTableName('catalog_product_bundle_selection');

        // Start by clearing products which don't feature in the files any more
        // This should also clear the related options, selections, and the values from the mapping table itself
        $this->startTimingStep('Delete removed bundles');
        $this->getConnection()->query(
            "DELETE FROM {$catalog_product_entity}
                WHERE entity_id IN (
                    SELECT bm.magento_id
                    FROM {$this->bundleMappingTable} bm
                    LEFT JOIN {$this->bundleTable} b
                        ON bm.sinch_id = b.sinch_id
                    WHERE b.sinch_id IS NULL
                )"
        );
        $this->endTimingStep();

        // Now bundle items no longer part of the bundle (options)
        // This should also drop selections, and the values from the mapping table
        $this->startTimingStep('Delete removed bundle options');
        $this->getConnection()->query(
            "DELETE FROM {$catalog_product_bundle_option}
                WHERE option_id IN (
                    SELECT bim.magento_option
                    FROM {$this->bundleItemsMappingTable} bim
                    LEFT JOIN {$this->bundleItemsTable} bi
                        ON bim.sinch_id = bi.sinch_item_id
                    WHERE bi.sinch_item_id IS NULL
                )"
        );
        $this->endTimingStep();

        // Now products (selections) no longer part of the items (options)
        // Also drops the values from the mapping table
        $this->startTimingStep('Delete removed bundle selections');
        $this->getConnection()->query(
            "DELETE FROM {$catalog_product_bundle_selection}
                WHERE selection_id IN (
                    SELECT bipm.magento_selection
                    FROM {$this->bundleItemsProductMappingTable} bipm
                    LEFT JOIN {$this->bundleItemsProductTable} bip
                        ON bipm.sinch_item_id = bip.sinch_item_id
                        AND bipm.sinch_product_id = bip.sinch_product_id
                    WHERE bip.sinch_item_id IS NULL
                    AND bip.sinch_product_id IS NULL
                )"
        );
        $this->endTimingStep();

        // Now we need to start adding the missing data, starting with the bundles themselves
        $this->startTimingStep('Create missing bundles');
        $attrSet = $this->dataHelper->getDefaultProductAttributeSet();
        // Create the products themselves
        $this->getConnection()->query(
            "INSERT INTO {$catalog_product_entity} (attribute_set_id, type_id, sku, updated_at, has_options, required_options, sinch_product_id) (
                SELECT :attrSet,
                       'bundle',
                       b.sku,
                       NOW(),
                       1,
                       1,
                       b.sinch_id
                FROM {$this->bundleTable} b
                LEFT JOIN {$this->bundleMappingTable} bm
                    ON b.sinch_id = bm.sinch_id
                WHERE bm.sinch_id IS NULL
            )",
            [":attrSet" => $attrSet]
        );
        // Insert the missing records into the mapping table
        $this->getConnection()->query(
            "INSERT INTO {$this->bundleMappingTable} (sinch_id, magento_id) (
                SELECT cpe.sinch_product_id, cpe.entity_id
                FROM {$catalog_product_entity} cpe
                LEFT JOIN {$this->bundleMappingTable} bm
                    ON cpe.sinch_product_id = bm.sinch_id
                WHERE bm.sinch_id IS NULL
                AND cpe.sinch_product_id IS NOT NULL
                AND cpe.type_id = 'bundle'
            )"
        );
        $this->endTimingStep();

        // Assign all mapped bundles to every website. The website assignment done by the main product
        // import only covers rows coming from Products.csv, so the bundle products created above would
        // otherwise never get a catalog_product_website row and would be invisible on the frontend
        // (and skipped by the price/stock indexers). Customer visibility is controlled separately by
        // the sinch_restrict group attribute further down.
        $this->startTimingStep('Assign bundles to websites');
        $this->getConnection()->query(
            "INSERT IGNORE INTO {$this->getTableName('catalog_product_website')} (product_id, website_id) (
                SELECT bm.magento_id, w.website_id
                FROM {$this->bundleMappingTable} bm
                CROSS JOIN {$this->getTableName('store_website')} w
                WHERE w.website_id != 0
            )"
        );
        $this->endTimingStep();

        $mergeMode = $this->dataHelper->productMergeMode();
        $ignore = $mergeMode ? "IGNORE" : "";
        $attrStatus = $this->dataHelper->getProductAttributeId('status');
        // Bundle product status (driven by the IsActive flag from the feed)
        $onDuplicate = $mergeMode ? "" : "ON DUPLICATE KEY UPDATE value = IF(b.is_active = 1,1,0)";
        $this->getConnection()->query(
            "INSERT $ignore INTO {$catalog_product_entity_int} (attribute_id, store_id, entity_id, value) (
                SELECT
                    :attrStatus,
                    0,
                    bm.magento_id,
                    IF(b.is_active = 1,1,0)
                FROM {$this->bundleMappingTable} bm
                INNER JOIN {$this->bundleTable} b
                    ON bm.sinch_id = b.sinch_id
            ) $onDuplicate",
            [":attrStatus" => $attrStatus]
        );

        // Bundle product name
        $onDuplicate = $mergeMode ? "" : "ON DUPLICATE KEY UPDATE value = b.name";

        $attrName = $this->dataHelper->getProductAttributeId('name');
        $this->getConnection()->query(
            "INSERT $ignore INTO {$catalog_product_entity_varchar} (attribute_id, store_id, entity_id, value) (
                SELECT
                    :attrName,
                    0,
                    bm.magento_id,
                    b.name
                FROM {$this->bundleMappingTable} bm
                INNER JOIN {$this->bundleTable} b
                    ON bm.sinch_id = b.sinch_id
            ) $onDuplicate",
            [":attrName" => $attrName]
        );

        // Bundle product description
        $onDuplicate = $mergeMode ? "" : "ON DUPLICATE KEY UPDATE value = b.description";

        $attrDescription = $this->dataHelper->getProductAttributeId('description');
        $this->getConnection()->query(
            "INSERT $ignore INTO {$catalog_product_entity_text} (attribute_id, store_id, entity_id, value) (
                SELECT
                    :attrDescription,
                    0,
                    bm.magento_id,
                    b.description
                FROM {$this->bundleMappingTable} bm
                INNER JOIN {$this->bundleTable} b
                    ON bm.sinch_id = b.sinch_id
            ) $onDuplicate",
            [":attrDescription" => $attrDescription]
        );

        // Bundle product visibility
        $onDuplicate = $mergeMode ? "" : "ON DUPLICATE KEY UPDATE value = IF(b.is_active = 1,4,0)";

        $attrVis = $this->dataHelper->getProductAttributeId('visibility');
        $this->getConnection()->query(
            "INSERT $ignore INTO {$catalog_product_entity_int} (attribute_id, store_id, entity_id, value) (
                SELECT
                    :attrVis,
                    0,
                    bm.magento_id,
                    IF(b.is_active = 1,4,0)
                FROM {$this->bundleMappingTable} bm
                INNER JOIN {$this->bundleTable} b
                    ON bm.sinch_id = b.sinch_id
            ) $onDuplicate",
            [":attrVis" => $attrVis]
        );

        // Bundle product tax class
        $onDuplicate = $mergeMode ? "" : "ON DUPLICATE KEY UPDATE value = 2";

        $attrTaxClassId = $this->dataHelper->getProductAttributeId('tax_class_id');
        $this->getConnection()->query(
            "INSERT $ignore INTO {$catalog_product_entity_int} (attribute_id, store_id, entity_id, value) (
                SELECT
                    :attrTaxClassId,
                    0,
                    bm.magento_id,
                    2
                FROM {$this->bundleMappingTable} bm
            ) $onDuplicate",
            [":attrTaxClassId" => $attrTaxClassId]
        );

        // Bundle product price
        $this->startTimingStep('Set price_type');
        $attrPriceType = $this->dataHelper->getProductAttributeId('price_type');
        // We need to establish which entries in the main bundle table had no price, and for those set
        // price_type to 0 (dynamic, price is calculated from the selections). The ones that did have a
        // price need price_type 1 (fixed). This does its own ON DUPLICATE because it should always apply the update
        $this->getConnection()->query(
            "INSERT INTO {$catalog_product_entity_int} (attribute_id, store_id, entity_id, value) (
                SELECT
                    :attrPriceType,
                    0,
                    bm.magento_id,
                    IF(b.price IS NULL, 0, 1)
                FROM {$this->bundleMappingTable} bm
                INNER JOIN {$this->bundleTable} b
                    ON bm.sinch_id = b.sinch_id
            ) ON DUPLICATE KEY UPDATE value = IF(b.price IS NULL, 0, 1)",
            [":attrPriceType" => $attrPriceType]
        );
        $this->endTimingStep();
        // Delete price records for any bundles not set as fixed price (if they exist)
        $this->startTimingStep('Delete pricing records for dynamic price bundles');
        $attrPrice = $this->dataHelper->getProductAttributeId('price');
        $this->getConnection()->query(
            "DELETE cped FROM {$catalog_product_entity_decimal} cped
            INNER JOIN {$this->bundleMappingTable} bm
                ON bm.magento_id = cped.entity_id
                AND cped.attribute_id = :attrPrice
            INNER JOIN {$this->bundleTable} b
                ON bm.sinch_id = b.sinch_id
            WHERE b.price IS NULL",
            [":attrPrice" => $attrPrice]
        );
        $this->endTimingStep();

        // Then insert price records (this also does its own ON DUPLICATE as price should always be updated from the file
        $this->startTimingStep('Insert pricing records');
        $this->getConnection()->query(
            "INSERT INTO {$catalog_product_entity_decimal} (attribute_id, store_id, entity_id, value) (
                SELECT
                    :attrPrice,
                    0,
                    bm.magento_id,
                    b.price
                FROM {$this->bundleMappingTable} bm
                INNER JOIN {$this->bundleTable} b
                    ON bm.sinch_id = b.sinch_id
                WHERE b.price IS NOT NULL
            ) ON DUPLICATE KEY UPDATE value = b.price",
            [":attrPrice" => $attrPrice]
        );
        $this->endTimingStep();


        // Now the missing options
        $this->startTimingStep('Create missing bundle options');
        $this->processMissingOptions();
        $this->endTimingStep();

        // Update options' name, position, required flag and input type
        $this->startTimingStep('Update option names and settings');
        $this->updateOptionNames();
        $this->endTimingStep();

        // Update selections settings (position, is_default, qty, can_change_qty, price)
        $this->startTimingStep('Update selection settings');
        $this->getConnection()->query(
            "UPDATE {$catalog_product_bundle_selection} bs
            INNER JOIN (
                SELECT bipm.magento_selection,
                       bip.position,
                       bip.is_default,
                       bip.qty,
                       IFNULL(bip.price_override, 0) AS price_value,
                       0 as can_change_qty
                FROM {$this->bundleItemsProductTable} bip
                INNER JOIN {$this->bundleItemsProductMappingTable} bipm
                    ON bip.sinch_item_id = bipm.sinch_item_id
                    AND bip.sinch_product_id = bipm.sinch_product_id
            ) sub
                ON bs.selection_id = sub.magento_selection
            SET bs.position = sub.position,
                bs.is_default = sub.is_default,
                bs.selection_qty = sub.qty,
                bs.selection_can_change_qty = sub.can_change_qty,
                bs.selection_price_value = sub.price_value,
                bs.selection_price_type = 0
            WHERE bs.position != sub.position
            OR bs.is_default != sub.is_default
            OR bs.selection_qty != sub.qty
            OR bs.selection_can_change_qty != sub.can_change_qty
            OR bs.selection_price_value != sub.price_value
            OR bs.selection_price_type != 0"
        );
        $this->endTimingStep();

        // And now the missing products
        $this->startTimingStep('Create missing bundle selections');
        $this->processMissingSelections();
        $this->endTimingStep();

        // And finally mark them as restricted to the correct groups
        $this->startTimingStep('Restrict bundles to appropriate groups');
        // First the bundles for which no group rules exist
        $sinchRestrictAttr = $this->dataHelper->getProductAttributeId('sinch_restrict');
        $this->getConnection()->query(
            "DELETE FROM {$catalog_product_entity_text}
            WHERE attribute_id = :attrId
            AND entity_id IN (
                SELECT bm.magento_id
                FROM {$this->bundleMappingTable} bm
                INNER JOIN {$this->bundleTable} b
                    ON bm.sinch_id = b.sinch_id
                WHERE NOT EXISTS (
                    SELECT bg.sinch_bundle_id
                    FROM {$this->bundleGroupTable} bg
                    WHERE bg.sinch_bundle_id = b.sinch_id
                )
            )",
            [":attrId" => $sinchRestrictAttr]
        );
        // Now the rest of the bundles
        // NB: the rule must use the raw Sinch account group IDs (as CustomCatalogVisibility does), because
        // that's the ID space getCurrentAccountGroupId() evaluates sinch_restrict against
        $this->getConnection()->query(
            "INSERT INTO {$catalog_product_entity_text} (attribute_id, store_id, entity_id, value) (
                SELECT * FROM (
                    SELECT :attrId as attr, 0 as store, bm.magento_id as entity_id, GROUP_CONCAT(bg.sinch_account_group ORDER BY bg.sinch_account_group ASC SEPARATOR ',') as value
                    FROM {$this->bundleGroupTable} bg
                    INNER JOIN {$this->bundleMappingTable} bm
                        ON bg.sinch_bundle_id = bm.sinch_id
                    GROUP BY bg.sinch_bundle_id
                ) new_values
            ) ON DUPLICATE KEY UPDATE value = new_values.value",
            [":attrId" => $sinchRestrictAttr]
        );
        $this->endTimingStep();

        $this->timingPrint();
    }

    /**
     * @inheritDoc
     */
    public function getRequiredFiles(): array
    {
        return [
            Download::FILE_BUNDLES,
            Download::FILE_BUNDLE_ITEMS,
            Download::FILE_BUNDLE_ITEMS_PRODUCTS,
            Download::FILE_BUNDLE_GROUPS,
        ];
    }

    private function createTablesIfRequired(): void
    {
        $catalog_product_entity = $this->getTableName('catalog_product_entity');
        $sinch_group_mapping = $this->getTableName('sinch_group_mapping');

        // Bundles
        // ID|Name|Description|Price|Sku|IsActive
        $this->getConnection()->query(
            "CREATE TABLE IF NOT EXISTS {$this->bundleTable} (
                sinch_id int(10) UNSIGNED NOT NULL PRIMARY KEY,
                name varchar(255) NOT NULL,
                description text,
                price decimal(10,2),
                sku varchar(128) NOT NULL UNIQUE,
                is_active int(1) NOT NULL DEFAULT 1
            )"
        );

        // Bundle Groups
        // BundleID|AccountGroupID
        $this->getConnection()->query(
            "CREATE TABLE IF NOT EXISTS {$this->bundleGroupTable} (
                sinch_bundle_id int(10) UNSIGNED NOT NULL,
                sinch_account_group int(10) UNSIGNED NOT NULL,
                PRIMARY KEY (sinch_bundle_id, sinch_account_group),
                FOREIGN KEY (sinch_bundle_id) REFERENCES {$this->bundleTable} (sinch_id) ON UPDATE CASCADE ON DELETE CASCADE,
                FOREIGN KEY (sinch_account_group) REFERENCES {$sinch_group_mapping} (sinch_id) ON UPDATE CASCADE ON DELETE CASCADE
            )"
        );

        // Bundle Items
        // ID|BundleID|Title|InputType|Required|Order
        $this->getConnection()->query(
            "CREATE TABLE IF NOT EXISTS {$this->bundleItemsTable} (
                sinch_item_id int(10) UNSIGNED NOT NULL PRIMARY KEY,
                sinch_bundle_id int(10) UNSIGNED NOT NULL,
                title varchar(255) NOT NULL,
                input_type varchar(50) NOT NULL,
                required int(1) NOT NULL DEFAULT 0,
                position int(10) NOT NULL DEFAULT 0,
                FOREIGN KEY (sinch_bundle_id) REFERENCES {$this->bundleTable} (sinch_id) ON UPDATE CASCADE ON DELETE CASCADE
            )"
        );

        // Bundle Item Products
        // BundleItemID|ProductID|ServiceID|Quantity|Order|IsDefault|PriceOverride
        $this->getConnection()->query(
            "CREATE TABLE IF NOT EXISTS {$this->bundleItemsProductTable} (
                sinch_item_id int(10) UNSIGNED NOT NULL,
                sinch_product_id int(10) NOT NULL,
                sinch_service_id int(10) NULL,
                qty int(10) NOT NULL,
                position int(10) NOT NULL,
                is_default int(1) NOT NULL DEFAULT 0,
                price_override decimal(12,2) NULL,
                PRIMARY KEY (sinch_item_id, sinch_product_id),
                FOREIGN KEY (sinch_item_id) REFERENCES {$this->bundleItemsTable} (sinch_item_id) ON UPDATE CASCADE ON DELETE CASCADE
            )"
        );

        // Bring tables created by older versions of this code up to the current feed format
        $this->dropTableIfPresent('sinch_bundle_categories'); // No longer produced by the export
        $this->addColumnIfMissing($this->bundleTable, 'description', 'text AFTER name');
        $this->addColumnIfMissing($this->bundleTable, 'is_active', 'int(1) NOT NULL DEFAULT 1');
        $this->dropColumnIfPresent($this->bundleTable, 'image_url');
        $this->dropColumnIfPresent($this->bundleTable, 'visibility');
        $this->addColumnIfMissing($this->bundleItemsTable, 'position', 'int(10) NOT NULL DEFAULT 0');
        $this->addColumnIfMissing($this->bundleItemsProductTable, 'sinch_service_id', 'int(10) NULL AFTER sinch_product_id');
        $this->addColumnIfMissing($this->bundleItemsProductTable, 'price_override', 'decimal(12,2) NULL');


        // Mapping tables for keeping track of which entities exist in Magento already
        // Can't have foreign keys (at least to the import tables) as it would preclude us from clearing them for import
        $this->getConnection()->query(
            "CREATE TABLE IF NOT EXISTS {$this->bundleMappingTable} (
                sinch_id int(10) UNSIGNED NOT NULL PRIMARY KEY,
                magento_id int(10) UNSIGNED NOT NULL UNIQUE,
                FOREIGN KEY (magento_id) REFERENCES {$catalog_product_entity} (entity_id) ON UPDATE CASCADE ON DELETE CASCADE
            )"
        );

        // This foreign keys to catalog_product_bundle_option
        $catalog_product_bundle_option = $this->getTableName('catalog_product_bundle_option');
        $this->getConnection()->query(
            "CREATE TABLE IF NOT EXISTS {$this->bundleItemsMappingTable} (
                sinch_id int(10) UNSIGNED NOT NULL PRIMARY KEY,
                magento_option int(10) UNSIGNED NOT NULL UNIQUE,
                FOREIGN KEY (magento_option) REFERENCES {$catalog_product_bundle_option} (option_id) ON UPDATE CASCADE ON DELETE CASCADE
            )"
        );

        // This foreign keys to catalog_product_bundle_selection
        $catalog_product_bundle_selection = $this->getTableName('catalog_product_bundle_selection');
        $this->getConnection()->query(
            "CREATE TABLE IF NOT EXISTS {$this->bundleItemsProductMappingTable} (
                sinch_item_id int(10) UNSIGNED NOT NULL,
                sinch_product_id int(10) UNSIGNED NOT NULL,
                magento_selection int(10) UNSIGNED NOT NULL UNIQUE,
                PRIMARY KEY (sinch_item_id, sinch_product_id),
                FOREIGN KEY (magento_selection) REFERENCES {$catalog_product_bundle_selection} (selection_id) ON UPDATE CASCADE ON DELETE CASCADE
            )"
        );
    }

    // Just inserts the missing options themselves, doesn't attempt to do the title (that will be done separately)
    private function processMissingOptions(): void
    {
        $catalog_product_bundle_option = $this->getTableName('catalog_product_bundle_option');

        $missingIds = $this->getConnection()->fetchCol(
            "SELECT sinch_item_id
            FROM {$this->bundleItemsTable} bi
            LEFT JOIN {$this->bundleItemsMappingTable} bim
                ON bi.sinch_item_id = bim.sinch_id
            WHERE bim.sinch_id IS NULL"
        );
        foreach ($missingIds as $missingId) {
            try {
                $result = $this->getConnection()->query(
                    "INSERT INTO {$catalog_product_bundle_option} (parent_id, required, position, type) (
                        SELECT bm.magento_id,
                               bi.required,
                               bi.position,
                               CASE WHEN UPPER(bi.input_type) = 'MULTI-SELECT' THEN 'multiple' ELSE 'select' END
                        FROM {$this->bundleItemsTable} bi
                        INNER JOIN {$this->bundleMappingTable} bm
                            ON bi.sinch_bundle_id = bm.sinch_id
                        WHERE bi.sinch_item_id = :itemId
                    )",
                    [":itemId" => $missingId]
                );
                if ($result->rowCount() === 0) {
                    // The bundle itself has no magento mapping, so there is no parent to attach the
                    // option to. LAST_INSERT_ID() would be stale here, so skip cleanly.
                    $this->logger->warning("Skipped bundle option ($missingId): parent bundle not in sinch_bundle_mapping (not in current bundles feed)");
                    continue;
                }
                // Option itself is inserted, now add it to the mapping table
                $this->getConnection()->query(
                    "INSERT INTO {$this->bundleItemsMappingTable} (sinch_id, magento_option) VALUES(:itemId, LAST_INSERT_ID())",
                    [":itemId" => $missingId]
                );
            } catch (\Exception $e) {
                $this->logger->warning("Got exception while inserting missing option ($missingId): " . $e->getMessage());
            }
        }
    }

    // Updates the title, position, required flag and input type for existing options
    private function updateOptionNames(): void
    {
        $catalog_product_bundle_option = $this->getTableName('catalog_product_bundle_option');
        $catalog_product_bundle_option_value = $this->getTableName('catalog_product_bundle_option_value');

        $this->getConnection()->query(
            "INSERT INTO {$catalog_product_bundle_option_value} (option_id, store_id, title, parent_product_id) (
                SELECT bim.magento_option,
                       0,
                       bi.title,
                       bm.magento_id
                FROM {$this->bundleItemsTable} bi
                INNER JOIN {$this->bundleItemsMappingTable} bim
                    ON bi.sinch_item_id = bim.sinch_id
                INNER JOIN {$this->bundleMappingTable} bm
                    ON bi.sinch_bundle_id = bm.sinch_id
            ) ON DUPLICATE KEY UPDATE title = bi.title"
        );

        // The InputType from the feed is text (Single-select / Multi-select), which maps onto the
        // Magento option types; position and required can also change between imports
        $this->getConnection()->query(
            "UPDATE {$catalog_product_bundle_option} bo
            INNER JOIN {$this->bundleItemsMappingTable} bim
                ON bo.option_id = bim.magento_option
            INNER JOIN {$this->bundleItemsTable} bi
                ON bi.sinch_item_id = bim.sinch_id
            SET bo.position = bi.position,
                bo.required = bi.required,
                bo.type = CASE WHEN UPPER(bi.input_type) = 'MULTI-SELECT' THEN 'multiple' ELSE 'select' END
            WHERE bo.position != bi.position
            OR bo.required != bi.required
            OR bo.type != CASE WHEN UPPER(bi.input_type) = 'MULTI-SELECT' THEN 'multiple' ELSE 'select' END"
        );
    }

    // Create missing selections for options. Doesn't attempt to set price type or value
    private function processMissingSelections(): void
    {
        $catalog_product_bundle_selection = $this->getTableName('catalog_product_bundle_selection');
        $sinch_products_mapping = $this->getTableName('sinch_products_mapping');

        $missingIds = $this->getConnection()->fetchAll(
            "SELECT bip.sinch_item_id, bip.sinch_product_id
            FROM {$this->bundleItemsProductTable} bip
            LEFT JOIN {$this->bundleItemsProductMappingTable} bipm
                ON bip.sinch_item_id = bipm.sinch_item_id
                AND bip.sinch_product_id = bipm.sinch_product_id
            WHERE bipm.sinch_product_id IS NULL
            AND bipm.sinch_item_id IS NULL"
        );

        foreach ($missingIds as $missingId) {
            try {
                $result = $this->getConnection()->query(
                    "INSERT INTO {$catalog_product_bundle_selection} (option_id, parent_product_id, product_id, position, is_default, selection_qty, selection_can_change_qty, selection_price_value, selection_price_type) (
                        SELECT bim.magento_option,
                               bm.magento_id,
                               spm.entity_id,
                               bip.position,
                               bip.is_default,
                               bip.qty,
                               0,
                               IFNULL(bip.price_override, 0),
                               0
                        FROM {$this->bundleItemsProductTable} bip
                        INNER JOIN {$this->bundleItemsTable} bi
                            ON bip.sinch_item_id = bi.sinch_item_id
                        INNER JOIN {$this->bundleItemsMappingTable} bim
                            ON bi.sinch_item_id = bim.sinch_id
                        INNER JOIN {$this->bundleMappingTable} bm
                            ON bi.sinch_bundle_id = bm.sinch_id
                        INNER JOIN {$sinch_products_mapping} spm
                            ON bip.sinch_product_id = spm.sinch_product_id
                        WHERE bip.sinch_item_id = :itemId
                        AND bip.sinch_product_id = :productId
                    )",
                    [":itemId" => $missingId["sinch_item_id"], ":productId" => $missingId["sinch_product_id"]]
                );
                if ($result->rowCount() === 0) {
                    // The referenced sinch product isn't in the current products feed, so there is no
                    // magento product to reference. LAST_INSERT_ID() would be stale here, so skip cleanly.
                    $this->logger->warning(
                        "Skipped bundle selection (sinch_option = {$missingId["sinch_item_id"]}, sinch_product = {$missingId["sinch_product_id"]}): product not in sinch_products_mapping (not in current products feed)"
                    );
                    continue;
                }
                // Selection inserted, now insert into the mapping table
                $this->getConnection()->query(
                    "INSERT INTO {$this->bundleItemsProductMappingTable} (sinch_item_id, sinch_product_id, magento_selection) VALUES(:itemId, :productId, LAST_INSERT_ID())",
                    [":itemId" => $missingId["sinch_item_id"], ":productId" => $missingId["sinch_product_id"]]
                );
            } catch (\Exception $e) {
                $this->logger->warning(
                    "Got exception while inserting missing selection (sinch_option = {$missingId["sinch_item_id"]}, sinch_product = {$missingId["sinch_product_id"]}): " . $e->getMessage()
                );
            }
        }
    }
}