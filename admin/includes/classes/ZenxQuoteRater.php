<?php
/**
 * zenX Quote-to-Order — admin shipping/freight rating panel engine.
 *
 * Builds a shipment from a quote's lines (linked product weight,
 * dimensions, cartons/pallets/coverage where the catalog has them,
 * with every number editable in the panel) and rates it through
 * zenX Elite Shipper when that module is installed: Ship parcel
 * rates UPS/FedEx/USPS and Ship freight rates LTL carriers, both
 * through Elite's configured Rate Source (ShipStation or direct).
 * No rating logic is duplicated here and nothing is booked —
 * picking a rate only fills the quote's shipping amount and
 * carrier/service note, and the amount stays manually editable.
 * Without Elite the panel explains that and manual pricing is
 * unaffected.
 */
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}
class ZenxQuoteRater
{
    private static $productColumns = null;
    private static $elite = null;
    private static $eliteChecked = false;

    public static function ratingEnabled(): bool
    {
        return ZenxQuoteManager::cfg('RATING_ENABLED', 'true') === 'true';
    }

    /** US states/territories for the destination/origin pickers. */
    public static function usStates(): array
    {
        return ['AL'=>'Alabama','AK'=>'Alaska','AZ'=>'Arizona','AR'=>'Arkansas',
        'CA'=>'California','CO'=>'Colorado','CT'=>'Connecticut','DE'=>'Delaware',
        'DC'=>'District of Columbia','FL'=>'Florida','GA'=>'Georgia','HI'=>'Hawaii',
        'ID'=>'Idaho','IL'=>'Illinois','IN'=>'Indiana','IA'=>'Iowa','KS'=>'Kansas',
        'KY'=>'Kentucky','LA'=>'Louisiana','ME'=>'Maine','MD'=>'Maryland',
        'MA'=>'Massachusetts','MI'=>'Michigan','MN'=>'Minnesota','MS'=>'Mississippi',
        'MO'=>'Missouri','MT'=>'Montana','NE'=>'Nebraska','NV'=>'Nevada',
        'NH'=>'New Hampshire','NJ'=>'New Jersey','NM'=>'New Mexico','NY'=>'New York',
        'NC'=>'North Carolina','ND'=>'North Dakota','OH'=>'Ohio','OK'=>'Oklahoma',
        'OR'=>'Oregon','PA'=>'Pennsylvania','RI'=>'Rhode Island','SC'=>'South Carolina',
        'SD'=>'South Dakota','TN'=>'Tennessee','TX'=>'Texas','UT'=>'Utah',
        'VT'=>'Vermont','VA'=>'Virginia','WA'=>'Washington','WV'=>'West Virginia',
        'WI'=>'Wisconsin','WY'=>'Wyoming','PR'=>'Puerto Rico','VI'=>'U.S. Virgin Islands',
        'GU'=>'Guam','AS'=>'American Samoa','MP'=>'Northern Mariana Islands'];
    }

    /** State a US ZIP belongs to ('' when not a known US ZIP). */
    public static function stateForZip(string $zip): string
    {
        $zip = trim($zip);
        if (!preg_match('/^(\d{3})\d{2}(?:-\d{4})?$/', $zip, $m)) return '';
        $p = (int)$m[1];
        $ranges = [[6,9,'PR'],[10,27,'MA'],[28,29,'RI'],[30,38,'NH'],[39,49,'ME'],
        [50,59,'VT'],[60,69,'CT'],[70,89,'NJ'],[100,149,'NY'],[150,196,'PA'],
        [197,199,'DE'],[200,205,'DC'],[206,219,'MD'],[220,246,'VA'],[247,268,'WV'],
        [270,289,'NC'],[290,299,'SC'],[300,319,'GA'],[320,349,'FL'],[350,369,'AL'],
        [370,385,'TN'],[386,397,'MS'],[398,399,'GA'],[400,427,'KY'],[430,458,'OH'],
        [460,479,'IN'],[480,499,'MI'],[500,528,'IA'],[530,549,'WI'],[550,567,'MN'],
        [570,577,'SD'],[580,588,'ND'],[590,599,'MT'],[600,629,'IL'],[630,658,'MO'],
        [660,679,'KS'],[680,693,'NE'],[700,714,'LA'],[716,729,'AR'],[730,749,'OK'],
        [750,799,'TX'],[800,816,'CO'],[820,831,'WY'],[832,838,'ID'],[840,847,'UT'],
        [850,865,'AZ'],[870,884,'NM'],[885,885,'TX'],[889,898,'NV'],[900,961,'CA'],
        [967,968,'HI'],[970,979,'OR'],[980,994,'WA'],[995,999,'AK']];
        foreach ($ranges as [$lo,$hi,$st]) if ($p >= $lo && $p <= $hi) return $st;
        return '';
    }

    /**
     * Validate a town/state/ZIP trio. Returns '' or a staff-readable
     * error. A ZIP/state mismatch (18951 + FL) is always an error:
     * rating it would price freight to the wrong state.
     */
    public static function addressError(string $city, string $state, string $zip, string $what = 'Destination'): string
    {
        $state = strtoupper(trim($state)); $zip = trim($zip);
        if (trim($city) === '') return $what . ' town is required.';
        if ($state === '' || !isset(self::usStates()[$state])) {
            return $what . ' state: choose a state from the list.';
        }
        if (!preg_match('/^\d{5}(?:-\d{4})?$/', $zip)) {
            return $what . ' ZIP must be a 5-digit ZIP code.';
        }
        $zipState = self::stateForZip($zip);
        if ($zipState !== '' && $zipState !== $state) {
            return $what . ' ZIP ' . $zip . ' is in ' . $zipState . ', not '
                . $state . ' — fix the state (or the ZIP) before rating/saving.';
        }
        return '';
    }

    /** Shop tax/home state (the old rating-default-state setting). */
    public static function homeState(): string
    {
        $st = strtoupper(trim(ZenxQuoteManager::cfg('RATING_DEFAULT_STATE', '')));
        return isset(self::usStates()[$st]) ? $st : '';
    }

    /**
     * Tax choice resolution: auto = charge only when the destination
     * is in the shop tax state, exempt out of state; charge/exempt
     * are staff overrides. Returns [choice, exempt|null, note];
     * exempt null = cannot tell (no destination/home state), keep
     * the quote's current tax setting.
     */
    public static function taxChoice(array $meta, string $destState): array
    {
        $choice = (string)($meta['tax_choice'] ?? 'auto');
        if (!in_array($choice, ['auto','charge','exempt'], true)) $choice = 'auto';
        $home = self::homeState();
        $destState = strtoupper(trim($destState));
        if ($choice === 'exempt') return [$choice, true, 'Tax exempt (staff choice).'];
        if ($choice === 'charge') return [$choice, false, 'Charge tax (staff choice).'];
        if ($home !== '' && $destState !== '') {
            return $destState === $home
                ? [$choice, false, 'Auto: destination is in ' . $home . ' — charge tax.']
                : [$choice, true, 'Auto: destination ' . $destState
                    . ' is out of state (' . $home . ' tax) — tax exempt.'];
        }
        return [$choice, null, 'Auto: pick a destination state to decide tax'
            . ($home === '' ? ' (set the shop tax state in Settings first)' : '') . '.'];
    }

    /** Customer account addresses for the address picker. */
    public static function customerAddresses(array $quote): array
    {
        global $db;
        $cid = (int)($quote['customers_id'] ?? 0);
        if ($cid <= 0 || !isset($db)) return [];
        $ab = defined('TABLE_ADDRESS_BOOK') ? TABLE_ADDRESS_BOOK
            : ((defined('DB_PREFIX') ? DB_PREFIX : '') . 'address_book');
        $zones = defined('TABLE_ZONES') ? TABLE_ZONES
            : ((defined('DB_PREFIX') ? DB_PREFIX : '') . 'zones');
        $out = [];
        try {
            $r = $db->Execute("SELECT ab.address_book_id, ab.entry_firstname,"
                . " ab.entry_lastname, ab.entry_company, ab.entry_street_address,"
                . " ab.entry_suburb, ab.entry_city, ab.entry_postcode, ab.entry_state,"
                . " z.zone_code FROM " . $ab . " ab LEFT JOIN " . $zones
                . " z ON z.zone_id = ab.entry_zone_id WHERE ab.customers_id = "
                . $cid . " ORDER BY ab.address_book_id");
            while (!$r->EOF) {
                $f = $r->fields;
                $state = strtoupper(trim((string)($f['zone_code'] ?? '')));
                if ($state === '' && strlen(trim((string)$f['entry_state'])) === 2) {
                    $state = strtoupper(trim((string)$f['entry_state']));
                }
                $zip = trim((string)$f['entry_postcode']);
                if ($state === '') $state = self::stateForZip($zip);
                $street = trim(trim((string)$f['entry_street_address'])
                    . ' ' . trim((string)($f['entry_suburb'] ?? '')));
                $label = trim(trim((string)$f['entry_firstname']) . ' '
                    . trim((string)$f['entry_lastname']));
                if (trim((string)$f['entry_company']) !== '') {
                    $label .= ($label !== '' ? ' — ' : '') . trim((string)$f['entry_company']);
                }
                $out[] = ['id' => (int)$f['address_book_id'], 'label' => $label,
                    'address' => $street, 'city' => trim((string)$f['entry_city']),
                    'state' => $state, 'zip' => $zip];
                $r->MoveNext();
            }
        } catch (Throwable $e) {
        }
        return $out;
    }

    /** Elite rater instance, or null when Elite is not usable here. */
    public static function elite()
    {
        if (self::$eliteChecked) return self::$elite;
        self::$eliteChecked = true;
        self::$elite = null;
        if (!defined('DIR_FS_CATALOG')) return null;
        $root = rtrim((string)DIR_FS_CATALOG, '/') . '/';
        if (!class_exists('zenxeliteshipper', false)) {
            $candidates = glob($root
                . 'zc_plugins/ZenxEliteShipper/*/catalog/includes/modules/shipping/zenxeliteshipper.php')
                ?: [];
            if ($candidates === []) return null;
            usort($candidates, 'strnatcasecmp');
            $file = end($candidates);
            if (!class_exists('base', false)) {
                foreach (['includes/classes/class.base.php',
                          'includes/classes/base.php'] as $baseFile) {
                    if (is_file($root . $baseFile)) {
                        require_once $root . $baseFile;
                        break;
                    }
                }
            }
            if (!class_exists('base', false)) return null;
            self::loadEliteConstants();
            try {
                require_once $file;
            } catch (Throwable $e) {
                return null;
            }
        }
        if (!class_exists('zenxeliteshipper', false)) return null;
        if (!class_exists('ZenxQuoteEliteRater', false)) {
            require_once __DIR__ . '/ZenxQuoteEliteRater.php';
        }
        try {
            self::$elite = new ZenxQuoteEliteRater();
        } catch (Throwable $e) {
            self::$elite = null;
        }
        return self::$elite;
    }

    /**
     * Elite settings live in the configuration table; the admin
     * bootstrap does not define every module constant, so define
     * the missing ones from the table (values never leave the
     * server — they are only read by Elite's own rating code).
     */
    private static function loadEliteConstants(): void
    {
        global $db;
        if (!isset($db) || !is_object($db)) return;
        $table = defined('TABLE_CONFIGURATION')
            ? TABLE_CONFIGURATION
            : ((defined('DB_PREFIX') ? DB_PREFIX : '') . 'configuration');
        try {
            $r = $db->Execute("SELECT configuration_key, configuration_value FROM "
                . $table . " WHERE configuration_key LIKE 'MODULE_SHIPPING_ZENXELITESHIPPER_%'");
            while (!$r->EOF) {
                $key = (string)$r->fields['configuration_key'];
                if (!defined($key)) define($key, (string)$r->fields['configuration_value']);
                $r->MoveNext();
            }
        } catch (Throwable $e) {
            // Rating will report Elite as unavailable.
        }
    }

    public static function eliteAvailable(): bool
    {
        return self::elite() !== null
            && defined('MODULE_SHIPPING_ZENXELITESHIPPER_STATUS')
            && MODULE_SHIPPING_ZENXELITESHIPPER_STATUS === 'True';
    }

    public static function rateSourceLabel(): string
    {
        $elite = self::elite();
        if ($elite === null) return '';
        return $elite->rateSource() === 'shipstation'
            ? 'ShipStation (via zenX Elite Shipper)'
            : 'Direct carrier accounts (via zenX Elite Shipper)';
    }

    private static function productColumns(): array
    {
        global $db;
        if (self::$productColumns !== null) return self::$productColumns;
        self::$productColumns = [];
        try {
            $r = $db->Execute("SHOW COLUMNS FROM " . TABLE_PRODUCTS);
            while (!$r->EOF) {
                self::$productColumns[(string)$r->fields['Field']] = true;
                $r->MoveNext();
            }
        } catch (Throwable $e) {
        }
        return self::$productColumns;
    }

    private static function productData(int $productsId): array
    {
        global $db;
        $cols = self::productColumns();
        $want = ['products_model', 'products_price', 'products_weight',
            'products_length', 'products_width', 'products_height',
            'products_quantity_order_min', 'products_pallet_qty',
            'manufacturers_id', 'master_categories_id',
            'product_ships_in_own_box', 'vendor',
            'zenx_vendor_shipping_tag', 'Shipping',
            'zenx_freight_class', 'products_freightquote_class',
            'zenx_freight_length', 'zenx_freight_width', 'zenx_freight_height',
            'products_freightquote_length', 'products_freightquote_width',
            'products_freightquote_height'];
        $customField = defined('MODULE_SHIPPING_ZENXELITESHIPPER_CUSTOM_FIELD_NAME')
            ? trim((string)MODULE_SHIPPING_ZENXELITESHIPPER_CUSTOM_FIELD_NAME) : '';
        if (preg_match('/^[A-Za-z0-9_]+$/', $customField)) $want[] = $customField;
        $select = [];
        foreach (array_unique($want) as $col) {
            if (isset($cols[$col])) $select[] = $col;
        }
        $row = [];
        if ($select !== [] && $productsId > 0) {
            try {
                $manTable = defined('TABLE_MANUFACTURERS') ? TABLE_MANUFACTURERS
                    : ((defined('DB_PREFIX') ? DB_PREFIX : '') . 'manufacturers');
                $colsSql = implode(',', array_map(static fn($c) => 'p.' . $c, $select));
                $r = $db->Execute("SELECT " . $colsSql
                    . ", m.manufacturers_name FROM " . TABLE_PRODUCTS . " p"
                    . " LEFT JOIN " . $manTable . " m"
                    . " ON m.manufacturers_id = p.manufacturers_id"
                    . " WHERE p.products_id = " . $productsId . " LIMIT 1");
                if (!$r->EOF) $row = $r->fields;
            } catch (Throwable $e) {
            }
        }
        // Description carries any stated per-carton weight
        // ("45 LB per CT"), which wins over weight x coverage.
        $row['products_description'] = '';
        if ($productsId > 0) {
            try {
                $descTable = defined('TABLE_PRODUCTS_DESCRIPTION')
                    ? TABLE_PRODUCTS_DESCRIPTION
                    : ((defined('DB_PREFIX') ? DB_PREFIX : '') . 'products_description');
                $lang = isset($_SESSION['languages_id'])
                    ? (int)$_SESSION['languages_id'] : 1;
                $rd = $db->Execute("SELECT products_description FROM "
                    . $descTable . " WHERE products_id = " . $productsId
                    . " AND language_id = " . $lang . " LIMIT 1");
                if (!$rd->EOF) {
                    $row['products_description'] =
                        (string)($rd->fields['products_description'] ?? '');
                }
            } catch (Throwable $e) {
            }
        }
        $row['__custom_field'] = $customField;
        $row['__custom_value'] = $customField !== ''
            ? (string)($row[$customField] ?? '') : '';
        return $row;
    }

    /**
     * Shipment lines from quote items. Carton lines carry whole
     * cartons (weight per carton = catalog weight x coverage when
     * the catalog sells by area); sq-ft lines carry total weight;
     * each lines carry units. Free-text lines have no catalog
     * weight and are flagged so staff can type a total weight.
     */
    public static function shipmentLines(array $items): array
    {
        $lines = [];
        foreach ($items as $it) {
            $pid = (int)($it['products_id'] ?? 0);
            $qty = (float)($it['qty'] ?? 0);
            if ($qty <= 0 || trim((string)($it['products_name'] ?? '')) === '') continue;
            $basis = (string)($it['unit_basis'] ?? 'each');
            $coverage = (float)($it['coverage_sqft'] ?? 0);
            $p = $pid > 0 ? self::productData($pid) : [];
            $weight = (float)($p['products_weight'] ?? 0);
            $orderMin = (float)($p['products_quantity_order_min'] ?? 0);
            $units = max(1, (int)ceil($qty - 0.000001));
            $unitWeight = $weight;
            $quantity = $qty;
            // A stated per-carton weight in the description
            // ("45 LB per CT") is the manufacturer's carton
            // weight and wins over catalog weight x coverage, so
            // the panel total matches the quote quantity totals.
            $cartonWeight = class_exists('ZenxQuoteManager', false)
                ? ZenxQuoteManager::cartonWeightForProduct($p) : 0.0;
            if ($basis === 'carton') {
                if ($cartonWeight > 0) {
                    $unitWeight = $cartonWeight;
                } elseif ($orderMin > 1) {
                    // Catalog weight is per square foot when the
                    // product is sold by area (order min = coverage).
                    $unitWeight = $weight * ($coverage > 0 ? $coverage : $orderMin);
                }
                $quantity = $coverage > 0 ? $qty * $coverage : $qty;
            } elseif ($basis === 'sqft') {
                $units = 1;
                $unitWeight = $weight > 0 ? $weight * $qty
                    : ($cartonWeight > 0 && $coverage > 0
                        ? $cartonWeight / $coverage * $qty : 0.0);
            }
            $weightKnown = $weight > 0 || $cartonWeight > 0;
            $palletQty = (float)($p['products_pallet_qty'] ?? 0);
            $pallets = 0;
            if ($unitWeight > 0 || $palletQty > 0) {
                $pallets = max(1, (int)ceil($unitWeight * $units / 2000));
                if ($palletQty > 0) {
                    $perPallet = $palletQty;
                    if ($orderMin > 1 && $perPallet / $orderMin < 10) {
                        $perPallet *= $orderMin;
                    }
                    $pallets = max($pallets,
                        (int)ceil($quantity / $perPallet - 0.000001));
                }
            }
            $freightDims = [
                (float)($p['zenx_freight_length'] ?? $p['products_freightquote_length'] ?? 0),
                (float)($p['zenx_freight_width'] ?? $p['products_freightquote_width'] ?? 0),
                (float)($p['zenx_freight_height'] ?? $p['products_freightquote_height'] ?? 0),
            ];
            $lines[] = [
                'pid' => $pid,
                'name' => (string)$it['products_name'],
                'model' => (string)($it['products_model'] ?? $p['products_model'] ?? ''),
                'qty' => $qty,
                'basis' => $basis,
                'coverage' => $coverage,
                'units' => $units,
                'quantity' => $quantity,
                'unit_weight' => round($unitWeight, 4),
                'total_weight' => round($unitWeight * $units, 2),
                'weight_known' => $weightKnown,
                'length' => (float)($p['products_length'] ?? 0),
                'width' => (float)($p['products_width'] ?? 0),
                'height' => (float)($p['products_height'] ?? 0),
                'freight_length' => $freightDims[0],
                'freight_width' => $freightDims[1],
                'freight_height' => $freightDims[2],
                'freight_class' => trim((string)($p['zenx_freight_class']
                    ?? $p['products_freightquote_class'] ?? '')),
                'pallet_qty' => $palletQty,
                'pallets' => $pallets,
                'pallet_rider' => false,
                'own_box' => (int)($p['product_ships_in_own_box'] ?? 0) === 1,
                'manufacturer_id' => (int)($p['manufacturers_id'] ?? 0),
                'master_category_id' => (int)($p['master_categories_id'] ?? 0),
                'custom_value' => (string)($p['__custom_value'] ?? ''),
                'vendor' => trim((string)($p['vendor'] ?? '')),
                'manufacturer' => trim((string)($p['manufacturers_name'] ?? '')),
                'price' => (float)($it['unit_price'] ?? 0),
                'line_total' => round($qty * (float)($it['unit_price'] ?? 0), 2),
            ];
        }
        // Light lines ride the heaviest line's pallet(s), exactly
        // as Elite consolidates freight (Dec 22, 2026): a 4 lb
        // transition line must not add its own pallet to a
        // 3,960 lb flooring quote (88 cartons = 2 pallets at
        // 963.6 sq ft/pallet, not 3). Heavy lines (at/over the rider threshold)
        // keep their own pallet(s); with no heavy line,
        // everything rides the heaviest line's pallet.
        if (count($lines) > 1) {
            $mainIdx = 0;
            foreach ($lines as $i => $line) {
                if ($line['total_weight'] > $lines[$mainIdx]['total_weight']) {
                    $mainIdx = $i;
                }
            }
            $riderMaxLb = max(0.0, (float)ZenxQuoteManager::cfg('PALLET_RIDER_MAX_LB', '150'));
            $hasHeavy = $lines[$mainIdx]['total_weight'] >= $riderMaxLb;
            foreach ($lines as $i => $line) {
                if ($i !== $mainIdx
                    && (!$hasHeavy || $line['total_weight'] < $riderMaxLb)) {
                    $lines[$i]['pallets'] = 0;
                    $lines[$i]['pallet_rider'] = true;
                }
            }
        }
        return $lines;
    }

    private static function eliteTable(string $suffix): ?string
    {
        global $db;
        $prefix = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        foreach (array_unique([$prefix . 'zenx_elite_shipping_' . $suffix,
                                'zenx_elite_shipping_' . $suffix]) as $table) {
            try {
                $r = $db->Execute("SELECT TABLE_NAME FROM information_schema.TABLES"
                    . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '"
                    . zen_db_input($table) . "' LIMIT 1");
                if (!$r->EOF) return $table;
            } catch (Throwable $e) {
            }
        }
        return null;
    }

    /**
     * Elite methods whose selections cover these lines (custom
     * field value, product or manufacturer), with their source.
     * Used only to preselect the ships-from and to suggest a
     * vendor-pickup location; staff can change both.
     */
    public static function eliteMethodsForLines(array $lines): array
    {
        global $db;
        $methodsTable = self::eliteTable('methods');
        $selectionsTable = self::eliteTable('method_selections');
        if ($methodsTable === null || $selectionsTable === null) return [];
        $customValues = [];
        $productIds = [];
        $manufacturerIds = [];
        foreach ($lines as $line) {
            if ($line['custom_value'] !== '') $customValues[] = $line['custom_value'];
            if ($line['pid'] > 0) $productIds[] = $line['pid'];
            if ($line['manufacturer_id'] > 0) $manufacturerIds[] = $line['manufacturer_id'];
        }
        $where = [];
        if ($customValues !== []) {
            $where[] = "(s.selection_type = 'custom_field' AND s.selection_value IN ('"
                . implode("','", array_map('zen_db_input', array_unique($customValues))) . "'))";
        }
        if ($productIds !== []) {
            $where[] = "(s.selection_type = 'product' AND s.selection_id IN ("
                . implode(',', array_unique($productIds)) . '))';
        }
        if ($manufacturerIds !== []) {
            $where[] = "(s.selection_type = 'manufacturer' AND s.selection_id IN ("
                . implode(',', array_unique($manufacturerIds)) . '))';
        }
        if ($where === []) return [];
        $carrierTable = self::eliteTable('carrier_configs');
        $methods = [];
        try {
            $r = $db->Execute("SELECT DISTINCT m.method_ref, m.admin_title, m.method_title,"
                . " m.enabled, m.sort_order, m.source_city, m.source_state, m.source_postcode"
                . " FROM " . $selectionsTable . " s JOIN " . $methodsTable . " m"
                . " ON m.method_ref = s.method_ref WHERE " . implode(' OR ', $where)
                . " ORDER BY m.sort_order, m.method_ref");
            while (!$r->EOF) {
                $methods[(int)$r->fields['method_ref']] = $r->fields;
                $r->MoveNext();
            }
            if ($carrierTable !== null && $methods !== []) {
                $r = $db->Execute("SELECT method_ref, carrier FROM " . $carrierTable
                    . " WHERE method_ref IN (" . implode(',', array_keys($methods)) . ')');
                while (!$r->EOF) {
                    $methods[(int)$r->fields['method_ref']]['carriers'][]
                        = strtolower((string)$r->fields['carrier']);
                    $r->MoveNext();
                }
            }
        } catch (Throwable $e) {
            return [];
        }
        return array_values($methods);
    }

    /** Distinct enabled Elite ships-from sources for the picker. */
    /** Vendor name from an Elite method title ("Vendor Pickup - A&M Supply", "A&M - Freight Shipping"). */
    private static function originVendor(string $title): string
    {
        $vendor = trim($title);
        $vendor = preg_replace('/^vendor pickup\s*[-\x{2013}\x{2014}]?\s*/iu', '', $vendor);
        $vendor = preg_replace('/\s*[-\x{2013}\x{2014}]\s*(freight( shipping)?|standard shipping.*|shipping|local|flooring|tools.*|not free shipping.*|knobs.*|knee pads.*)$/iu', '', $vendor);
        return trim((string)$vendor) !== '' ? trim((string)$vendor) : trim($title);
    }

    /**
     * Every Elite ship-from / vendor location (admin only), grouped
     * by vendor: one entry per vendor + town/state/ZIP, so a vendor
     * with several warehouses (e.g. freight + pickup locations)
     * lists each one. Method sources and vendor-pickup regions both count, so
     * every branch Elite knows lists. Locations Elite does not
     * store cannot be listed — add them in Elite to appear.
     */
    public static function eliteOrigins(): array
    {
        global $db;
        $methodsTable = self::eliteTable('methods');
        if ($methodsTable === null) return [];
        $origins = [];
        $rows = [];
        try {
            $r = $db->Execute("SELECT admin_title, source_city, source_state, source_postcode"
                . " FROM " . $methodsTable
                . " WHERE enabled = 1 AND source_postcode <> '' ORDER BY sort_order, method_ref");
            while (!$r->EOF) {
                $vendor = self::originVendor((string)$r->fields['admin_title']);
                $city = trim((string)$r->fields['source_city']);
                $state = strtoupper(trim((string)$r->fields['source_state']));
                $postcode = trim((string)$r->fields['source_postcode']);
                $rows[] = ['vendor' => $vendor, 'city' => $city,
                    'state' => $state, 'postcode' => $postcode];
                $r->MoveNext();
            }
        } catch (Throwable $e) {
        }
        // Vendor-pickup regions are locations too: a warehouse that
        // only exists as a pickup region on a method (e.g. a second
        // branch) must still list as a ships-from origin.
        $regionsTable = self::eliteTable('regions');
        if ($regionsTable !== null) {
            try {
                $r = $db->Execute("SELECT m.admin_title, r.source_city, r.source_state, r.source_postcode"
                    . " FROM " . $regionsTable . " r JOIN " . $methodsTable
                    . " m ON m.method_ref = r.method_ref"
                    . " WHERE m.enabled = 1 AND r.definition_type = 'geolocation'"
                    . " AND r.source_postcode <> '' ORDER BY m.sort_order, r.sort_order, r.id");
                while (!$r->EOF) {
                    $rows[] = ['vendor' => self::originVendor((string)$r->fields['admin_title']),
                        'city' => trim((string)$r->fields['source_city']),
                        'state' => strtoupper(trim((string)$r->fields['source_state'])),
                        'postcode' => trim((string)$r->fields['source_postcode'])];
                    $r->MoveNext();
                }
            } catch (Throwable $e) {
            }
        }
        // Merge vendor spellings where one is a prefix of another
        // ("A&M" freight vs "A&M Supply" pickup = one vendor).
        $vendors = array_values(array_unique(array_column($rows, 'vendor')));
        $canonical = [];
        foreach ($vendors as $vendor) {
            $canonical[$vendor] = $vendor;
            foreach ($vendors as $other) {
                if ($other !== $vendor
                    && stripos($other, $vendor . ' ') === 0
                    && strlen($other) > strlen($canonical[$vendor])) {
                    $canonical[$vendor] = $other;
                }
            }
        }
        foreach ($rows as $row) {
            $vendor = $canonical[$row['vendor']];
            $key = strtoupper($vendor) . '|' . strtoupper($row['city'])
                . '|' . $row['state'] . '|' . $row['postcode'];
            if (!isset($origins[$key])) {
                $origins[$key] = ['label' => $vendor, 'vendor' => $vendor,
                    'city' => $row['city'], 'state' => $row['state'],
                    'postcode' => $row['postcode']];
            }
        }
        $origins = array_values($origins);
        usort($origins, static fn($a, $b) =>
            strcasecmp($a['vendor'], $b['vendor'])
                ?: strcasecmp($a['city'], $b['city'])
                ?: strcmp($a['postcode'], $b['postcode']));
        return $origins;
    }

    private static function scoreMethod(array $method, string $type): float
    {
        $title = strtolower((string)($method['admin_title'] ?? '')
            . ' ' . (string)($method['method_title'] ?? ''));
        $carriers = $method['carriers'] ?? [];
        $score = 0.0;
        if ($type === 'ship_freight') {
            if (in_array('freight', $carriers, true)) $score += 50;
            if (strpos($title, 'freight') !== false) $score += 30;
        } else {
            if (array_intersect($carriers, ['ups', 'fedex', 'usps']) !== []) $score += 50;
            if (strpos($title, 'freight') !== false) $score -= 20;
        }
        foreach (['pickup', 'free', 'local'] as $word) {
            if (strpos($title, $word) !== false) $score -= 40;
        }
        return $score - ((float)($method['sort_order'] ?? 0) / 1000);
    }

    /**
     * Panel defaults for a quote: computed weight/packages/pallets,
     * destination from the questionnaire (or saved rating inputs),
     * ships-from preselected from the Elite method covering the
     * items, and a vendor-pickup suggestion when Elite has one.
     */
    public static function defaults(array $quote, array $items, string $type): array
    {
        $lines = self::shipmentLines($items);
        $meta = [];
        $rawMeta = trim((string)($quote['fulfillment_meta'] ?? ''));
        if ($rawMeta !== '') {
            $decoded = json_decode($rawMeta, true);
            if (is_array($decoded)) $meta = $decoded;
        }
        $answers = ZenxQuoteManager::questionnaireAnswers($quote);
        $totalWeight = round(array_sum(array_column($lines, 'total_weight')), 2);
        $units = array_sum(array_column($lines, 'units'));
        $packages = self::defaultPackages($lines);
        $pallets = array_sum(array_column($lines, 'pallets'));
        $palletNotes = [];
        foreach ($lines as $line) {
            if (!empty($line['pallet_rider'])) {
                $palletNotes[] = $line['model'] !== ''
                    ? $line['model'] . ' rides the main pallet(s)'
                    : 'Light line rides the main pallet(s)';
            } elseif ((float)$line['pallet_qty'] > 0
                && (float)$line['coverage'] > 0) {
                $perPalletSqft = (float)$line['pallet_qty'];
                $orderMin = (float)($line['coverage'] ?? 0);
                // pallet_qty on area-sold flooring is sq ft/pallet
                // when it divides to a sane carton count.
                $cartonsPerPallet = $perPalletSqft / $orderMin;
                if ($cartonsPerPallet >= 10) {
                    $palletNotes[] = ZenxQuoteManager::qty($perPalletSqft)
                        . ' sq ft/pallet ('
                        . ZenxQuoteManager::qty($cartonsPerPallet)
                        . ' cartons)';
                }
            }
        }
        $palletNote = implode(' · ', array_unique($palletNotes));
        $dims = [0.0, 0.0, 0.0];
        foreach ($packages as $package) {
            $dims[0] = max($dims[0], (float)($package['length'] ?? 0));
            $dims[1] = max($dims[1], (float)($package['width'] ?? 0));
            $dims[2] = max($dims[2], (float)($package['height'] ?? 0));
        }
        $palletDims = [48.0, 40.0, 48.0];
        foreach ($lines as $line) {
            // Blank freight height: same auto pallet height
            // Elite rates at checkout (stack on the footprint
            // plus the pallet), so the panel default matches.
            $freightHeight = (float)$line['freight_height'];
            if ($freightHeight <= 0
                && (float)$line['freight_length'] > 0
                && (float)$line['freight_width'] > 0
                && self::elite() !== null
                && method_exists('zenxeliteshipper', 'autoPalletHeight')) {
                $palletIn = defined('MODULE_SHIPPING_ZENXELITESHIPPER_FREIGHT_PALLET_HEIGHT_IN')
                    ? (float)MODULE_SHIPPING_ZENXELITESHIPPER_FREIGHT_PALLET_HEIGHT_IN : 5.0;
                $auto = zenxeliteshipper::autoPalletHeight(
                    (float)$line['freight_length'],
                    (float)$line['freight_width'],
                    (float)$line['length'], (float)$line['width'],
                    (float)$line['height'],
                    max(1, (int)ceil((int)$line['units']
                        / max(1, (int)$line['pallets']))),
                    max(0.0, $palletIn));
                if ($auto > 0) $freightHeight = (float)$auto;
            }
            $candidate = [
                $line['freight_length'] > 0 ? $line['freight_length'] : $line['length'],
                $line['freight_width'] > 0 ? $line['freight_width'] : $line['width'],
                $freightHeight > 0 ? $freightHeight : $line['height'],
            ];
            if (min($candidate) > 0) {
                $palletDims = $candidate;
                break;
            }
        }
        // Ships-from: best Elite method for these items, else store.
        $elite = self::elite();
        $origin = $elite !== null ? $elite->storeOrigin() : [
            'name' => defined('STORE_NAME') ? (string)STORE_NAME : 'Store',
            'city' => '', 'state' => '',
            'postcode' => defined('SHIPPING_ORIGIN_ZIP')
                ? (string)SHIPPING_ORIGIN_ZIP : '',
            'country' => 'US', 'label' => 'Store origin',
        ];
        $originLabel = 'Store origin';
        $originAuto = '';
        $vendorPickup = '';
        $originWarnings = [];
        $methods = self::eliteMethodsForLines($lines);
        $enabled = array_values(array_filter($methods,
            static fn($m) => (int)($m['enabled'] ?? 0) === 1));
        if ($enabled !== []) {
            $sorted = $enabled;
            usort($sorted, static fn($a, $b)
                => self::scoreMethod($b, $type) <=> self::scoreMethod($a, $type));
            $best = $sorted[0];
            if (trim((string)($best['source_postcode'] ?? '')) !== '') {
                $origin = array_merge($origin, [
                    'city' => trim((string)$best['source_city']),
                    'state' => strtoupper(trim((string)$best['source_state'])),
                    'postcode' => trim((string)$best['source_postcode']),
                ]);
                $originLabel = trim((string)$best['admin_title']);
                $makers = array_values(array_unique(array_filter(array_merge(
                    array_column($lines, 'manufacturer'),
                    array_column($lines, 'vendor')))));
                $originAuto = 'Auto from Elite method “' . $originLabel . '”'
                    . ($makers !== [] ? ' for ' . implode(', ', $makers) : '')
                    . ' — ships from ' . trim((string)$best['source_city']) . ', '
                    . strtoupper(trim((string)$best['source_state'])) . ' '
                    . trim((string)$best['source_postcode']) . '. Change it below if needed.';
            }
            $sources = [];
            foreach ($enabled as $method) {
                $title = strtolower((string)$method['admin_title']);
                if (strpos($title, 'pickup') !== false && $vendorPickup === '') {
                    $name = trim(preg_replace('/^vendor pickup\s*[-–—]?\s*/i', '',
                        (string)$method['admin_title']));
                    $vendorPickup = $name . ' — '
                        . trim((string)$method['source_city'] . ', '
                        . strtoupper((string)$method['source_state']) . ' '
                        . (string)$method['source_postcode']);
                }
                if (self::scoreMethod($method, $type) > 0
                    && trim((string)($method['source_postcode'] ?? '')) !== '') {
                    $sources[strtoupper(trim((string)$method['source_city'])) . ' '
                        . trim((string)$method['source_postcode'])] = true;
                }
            }
            if (count($sources) > 1) {
                $originWarnings[] = 'These items match Elite methods shipping from '
                    . 'more than one place (' . implode('; ', array_keys($sources))
                    . '). Rating below uses the one ships-from shown for everything — '
                    . 'split the quote if they really ship separately.';
            }
        }
        // A ships-from staff already saved on this quote wins over
        // the auto pick, so reopening never silently re-rates from
        // somewhere else. The auto note above still shows what
        // Elite would pick from the items' manufacturer/vendor.
        if (trim((string)($meta['origin_zip'] ?? '')) !== '') {
            $origin = array_merge($origin, [
                'city' => trim((string)($meta['origin_city'] ?? '')),
                'state' => strtoupper(trim((string)($meta['origin_state'] ?? ''))),
                'postcode' => trim((string)$meta['origin_zip']),
            ]);
            if (trim((string)($meta['origin_label'] ?? '')) !== '') {
                $originLabel = trim((string)$meta['origin_label']);
            }
        }
        // Store origin carries only a ZIP in core Zen Cart; fill
        // town/state from an Elite source at the same ZIP so parcel
        // rating has a complete ship-from.
        if ((trim((string)($origin['city'] ?? '')) === ''
                || trim((string)($origin['state'] ?? '')) === '')
            && trim((string)($origin['postcode'] ?? '')) !== '') {
            foreach (self::eliteOrigins() as $candidate) {
                if ($candidate['postcode'] === trim((string)$origin['postcode'])) {
                    if (trim((string)($origin['city'] ?? '')) === '') {
                        $origin['city'] = $candidate['city'];
                    }
                    if (trim((string)($origin['state'] ?? '')) === '') {
                        $origin['state'] = $candidate['state'];
                    }
                    break;
                }
            }
        }
        $unknownWeight = [];
        foreach ($lines as $line) {
            if (!$line['weight_known']) $unknownWeight[] = $line['name'];
        }
        // Destination: saved rating inputs first, else the
        // customer's town/ZIP. State comes from the ZIP itself —
        // never from a shop-wide default (that is how a PA ZIP
        // once rated as FL). A saved state that disagrees with
        // its ZIP is corrected here and flagged, not rated.
        $destCity = trim((string)($meta['dest_city'] ?? $answers['town'] ?? ''));
        $destZip = trim((string)($meta['dest_zip'] ?? $answers['zip'] ?? ''));
        $destState = strtoupper(trim((string)($meta['dest_state'] ?? '')));
        $zipState = self::stateForZip($destZip);
        if ($zipState !== '' && $destState !== '' && $destState !== $zipState) {
            $originWarnings[] = 'Destination state was saved as ' . $destState
                . ' but ZIP ' . $destZip . ' is in ' . $zipState
                . ' — corrected to ' . $zipState . '. Re-rate before sending.';
            $destState = $zipState;
        } elseif ($destState === '') {
            $destState = $zipState;
        }
        [$taxChoice, $taxExemptAuto, $taxNote] = self::taxChoice($meta, $destState);
        return [
            'lines' => $lines,
            'total_weight' => $totalWeight,
            'units' => $units,
            'package_count' => count($packages),
            'packages' => $packages,
            'pallets' => max(1, $pallets),
            'pallet_note' => $palletNote,
            'dims' => $dims,
            'pallet_dims' => $palletDims,
            'freight_class' => $lines[0]['freight_class'] ?? '',
            'origin' => $origin,
            'origin_label' => $originLabel,
            'origins' => self::eliteOrigins(),
            'vendor_pickup_suggestion' => $vendorPickup,
            'warnings' => $originWarnings,
            'unknown_weight' => $unknownWeight,
            'dest_city' => $destCity,
            'dest_state' => $destState,
            'dest_zip' => $destZip,
            'dest_address' => (string)($meta['dest_address'] ?? ''),
            'dest_source' => (string)($meta['dest_source']
                ?? ($destZip !== '' ? 'questionnaire' : 'manual')),
            'customer_addresses' => self::customerAddresses($quote),
            'tax_choice' => $taxChoice,
            'tax_exempt_auto' => $taxExemptAuto,
            'tax_note' => $taxNote,
            'home_state' => self::homeState(),
            'origin_auto' => $originAuto,
            'residential' => (string)($meta['residential'] ?? 'residential'),
            'delivery_location' => (string)($meta['delivery_location'] ?? 'Residence'),
            'destination_type' => (string)($meta['destination_type']
                ?? $meta['delivery_location']
                ?? ((($meta['residential'] ?? 'residential') === 'commercial')
                    ? 'Commercial - No Dock' : 'Residence')),
            'liftgate' => array_key_exists('liftgate', $meta) ? !empty($meta['liftgate']) : true,
            'meta' => $meta,
        ];
    }

    /** Default parcel packages: cartons/own-box alone, small items packed by Elite. */
    private static function defaultPackages(array $lines): array
    {
        $packages = [];
        $packable = [];
        foreach ($lines as $line) {
            if ($line['basis'] === 'carton' || $line['own_box'] || $line['basis'] === 'sqft') {
                for ($i = 0; $i < $line['units']; $i++) {
                    $packages[] = [
                        'weight' => max(0.01, $line['unit_weight']),
                        'length' => $line['length'],
                        'width' => $line['width'],
                        'height' => $line['height'],
                        'units' => 1,
                    ];
                }
            } else {
                $packable[] = $line;
            }
        }
        if ($packable !== []) {
            $elite = self::elite();
            if ($elite !== null && class_exists('zenxeliteshipper', false)) {
                $packed = zenxeliteshipper::advancedPackages(
                    $packable, 70.0, '', [], $elite->eliteBoxes());
                foreach ($packed as $package) {
                    $packages[] = [
                        'weight' => max(0.01, (float)$package['weight']),
                        'length' => (float)($package['length'] ?? 0),
                        'width' => (float)($package['width'] ?? 0),
                        'height' => (float)($package['height'] ?? 0),
                        'units' => (int)($package['units'] ?? 1),
                    ];
                }
            } else {
                foreach ($packable as $line) {
                    for ($i = 0; $i < $line['units']; $i++) {
                        $packages[] = [
                            'weight' => max(0.01, $line['unit_weight']),
                            'length' => $line['length'],
                            'width' => $line['width'],
                            'height' => $line['height'],
                            'units' => 1,
                        ];
                    }
                }
            }
        }
        return $packages === [] ? [[
            'weight' => 0.01, 'length' => 0, 'width' => 0, 'height' => 0, 'units' => 1,
        ]] : $packages;
    }

    private static function servicesFor(string $carrier): array
    {
        $key = 'MODULE_SHIPPING_ZENXELITESHIPPER_DIRECT_'
            . strtoupper($carrier) . '_SERVICES';
        $services = [];
        if (defined($key)) {
            foreach (explode(',', strtolower((string)constant($key))) as $entry) {
                $code = trim(explode('=', trim($entry), 2)[0]);
                if ($code !== '' && $code !== '--none--') $services[] = $code;
            }
        }
        if ($services === []) {
            $services = [
                'ups' => ['ups_ground'],
                'fedex' => ['fedex_ground', 'fedex_home_delivery'],
                'usps' => ['usps_ground_advantage', 'usps_priority_mail'],
            ][$carrier] ?? [];
        }
        return array_values(array_unique($services));
    }

    /**
     * Rate a quote shipment. $input keys: type, dest_city/state/zip/
     * address/country, residential, delivery_location, liftgate,
     * inside_delivery, carriers[], origin_city/state/zip/label,
     * total_weight, package_count, pkg_length/width/height,
     * pallet_count, freight_class. Returns
     * [rates, error, warnings, summary]; rates are
     * [carrier, service, cost, days, code, terminal].
     */
    public static function rate(array $quote, array $items, array $input): array
    {
        $type = ($input['type'] ?? '') === 'ship_parcel' ? 'ship_parcel' : 'ship_freight';
        if (!self::ratingEnabled()) {
            return [[], 'Shipping rating is turned off in zenX Quote settings. '
                . 'Type the amount manually instead.', [], []];
        }
        $elite = self::elite();
        if ($elite === null || !self::eliteAvailable()) {
            return [[], 'zenX Elite Shipper is not installed/enabled on this store, '
                . 'so live parcel/freight rating is unavailable here. '
                . 'Type the amount manually instead.', [], []];
        }
        $defaults = self::defaults($quote, $items, $type);
        $lines = $defaults['lines'];
        if ($lines === []) {
            return [[], 'Add at least one item line before rating.', [], []];
        }
        $destZip = trim((string)($input['dest_zip'] ?? ''));
        $destCity = trim((string)($input['dest_city'] ?? ''));
        $destState = strtoupper(trim((string)($input['dest_state'] ?? '')));
        $destError = self::addressError($destCity, $destState, $destZip, 'Destination');
        if ($destError !== '') {
            return [[], $destError, [], []];
        }
        $totalWeight = (float)($input['total_weight'] ?? 0);
        if ($totalWeight <= 0) $totalWeight = $defaults['total_weight'];
        if ($totalWeight <= 0) {
            return [[], 'No weight is known for these items'
                . ($defaults['unknown_weight'] !== []
                    ? ' (' . implode(', ', $defaults['unknown_weight']) . ')' : '')
                . '. Type the total weight in pounds and rate again.', [], []];
        }
        $origin = [
            'name' => defined('STORE_NAME') ? (string)STORE_NAME : 'Store',
            'address' => '',
            'city' => trim((string)($input['origin_city'] ?? $defaults['origin']['city'] ?? '')),
            'state' => strtoupper(trim((string)($input['origin_state']
                ?? $defaults['origin']['state'] ?? ''))),
            'postcode' => trim((string)($input['origin_zip']
                ?? $defaults['origin']['postcode'] ?? '')),
            'country' => 'US',
            'label' => trim((string)($input['origin_label'] ?? $defaults['origin_label'])),
        ];
        $originError = self::addressError((string)$origin['city'],
            (string)$origin['state'], (string)$origin['postcode'], 'Ships-from');
        if ($originError !== '') {
            return [[], $originError, [], []];
        }
        $residential = ($input['residential'] ?? 'residential') !== 'commercial';
        $dest = [
            'name' => trim((string)($quote['customer_name'] ?? '')) !== ''
                ? (string)$quote['customer_name'] : 'Customer',
            'company' => (string)($quote['customer_company'] ?? ''),
            'phone' => (string)($quote['customer_phone'] ?? ''),
            'address' => trim((string)($input['dest_address'] ?? '')),
            'street' => trim((string)($input['dest_address'] ?? '')),
            'city' => $destCity,
            'state' => $destState,
            'postcode' => $destZip,
            'country' => strtoupper(trim((string)($input['dest_country'] ?? 'US'))) ?: 'US',
            'residential' => $residential,
            'residential_informed' => true,
            'residential_mode' => 'company',
        ];
        $subtotal = array_sum(array_column($lines, 'line_total'));
        $debug = [];
        $rates = [];
        $summary = [
            'type' => $type,
            'total_weight' => round($totalWeight, 2),
            'origin' => trim($origin['city'] . ', ' . $origin['state']
                . ' ' . $origin['postcode']),
            'dest' => trim($destCity . ', ' . $destState . ' ' . $destZip),
            'source' => self::rateSourceLabel(),
            'origin_label' => $origin['label'],
            'route' => trim($origin['label'] . ' — ' . $origin['city'] . ', '
                . $origin['state'] . ' ' . $origin['postcode'])
                . ' → ' . trim($destCity . ', ' . $destState . ' ' . $destZip),
        ];
        if ($type === 'ship_parcel') {
            $packages = self::parcelPackages($defaults, $input, $totalWeight);
            $summary['package_count'] = count($packages);
            $group = [
                'key' => 'zenx-quote-parcel',
                'type' => 'parcel',
                'origin' => $origin,
                'packages' => $packages,
                'items' => $lines,
                'weight' => array_sum(array_column($packages, 'weight')),
                'subtotal' => $subtotal,
                'units' => $defaults['units'],
            ];
            $carriers = array_values(array_intersect(
                ['ups', 'fedex', 'usps'],
                array_map('strtolower', (array)($input['carriers'] ?? ['ups', 'fedex', 'usps']))));
            if ($carriers === []) $carriers = ['ups', 'fedex', 'usps'];
            $labels = ['ups' => 'UPS', 'fedex' => 'FedEx', 'usps' => 'USPS'];
            foreach ($carriers as $carrier) {
                $services = self::servicesFor($carrier);
                $overrides = ['residential' => $residential ? 'yes' : 'no'];
                try {
                    $found = $elite->rateSource() === 'shipstation'
                        ? $elite->shipstationCarrierRates($carrier, $group, $dest,
                            $services, $overrides, $debug)
                        : $elite->directCarrierRates($carrier, $group, $dest,
                            $services, $overrides);
                } catch (Throwable $e) {
                    $debug[] = $labels[$carrier] . ' rating failed: ' . $e->getMessage();
                    $found = [];
                }
                foreach ((array)$found as $code => $row) {
                    if (!is_array($row) || (float)($row['cost'] ?? 0) <= 0) continue;
                    $rates[] = [
                        'carrier' => $labels[$carrier],
                        'service' => (string)($row['name'] ?? $code),
                        'cost' => round((float)$row['cost'], 2),
                        'days' => isset($row['days']) && $row['days'] !== null
                            ? (int)$row['days'] : null,
                        'days_max' => isset($row['days_max']) && $row['days_max'] !== null
                            ? (int)$row['days_max'] : null,
                        'code' => (string)$code,
                        'terminal' => '',
                    ];
                }
            }
        } else {
            $freightLines = self::freightLines($defaults, $input, $totalWeight);
            $summary['pallet_count'] = (int)($input['pallet_count'] ?? 0) > 0
                ? (int)$input['pallet_count'] : $defaults['pallets'];
            $group = [
                'key' => 'zenx-quote-freight',
                'type' => 'freight',
                'origin' => $origin,
                'packages' => [],
                'items' => $freightLines,
                'weight' => $totalWeight,
                'subtotal' => $subtotal,
                'units' => $defaults['units'],
            ];
            $location = trim((string)($input['delivery_location'] ?? ''));
            if (!in_array($location, ['Residence', 'Commercial - No Dock',
                    'Commercial - With Dock', 'Construction Site',
                    'Terminal Pickup'], true)) {
                $location = $residential ? 'Residence' : 'Commercial - No Dock';
            }
            $json = [
                'delivery_location' => $location,
                'liftgate' => !empty($input['liftgate']),
                'inside_delivery' => !empty($input['inside_delivery']),
            ];
            $freightClass = trim((string)($input['freight_class'] ?? ''));
            if ($freightClass !== '') $json['freight_class'] = $freightClass;
            // Elite's customer delivery-location picker must not
            // override the location staff picked in this panel.
            $saved = [];
            foreach (['REQUEST', 'SESSION', 'COOKIE'] as $bag) {
                $saved[$bag] = $GLOBALS['_' . $bag]['zenx_elite_delivery_location'] ?? null;
                unset($GLOBALS['_' . $bag]['zenx_elite_delivery_location']);
            }
            try {
                $found = $elite->quoteFreight(
                    ['method_ref' => 0], [], $group, $dest,
                    ['services' => ''], $json, $debug);
            } catch (Throwable $e) {
                $debug[] = 'Freight rating failed: ' . $e->getMessage();
                $found = [];
            }
            foreach ($saved as $bag => $value) {
                if ($value !== null) {
                    $GLOBALS['_' . $bag]['zenx_elite_delivery_location'] = $value;
                }
            }
            foreach ((array)$found as $code => $row) {
                if (!is_array($row) || (float)($row['cost'] ?? 0) <= 0) continue;
                $terminal = trim((string)($row['terminal_name'] ?? '')
                    . ' ' . (string)($row['terminal_address'] ?? '')
                    . ' ' . (string)($row['terminal_phone'] ?? ''));
                $rates[] = [
                    'carrier' => trim((string)($row['carrier_name'] ?? '')) !== ''
                        ? (string)$row['carrier_name'] : 'Freight',
                    'service' => (string)($row['name'] ?? $code),
                    'cost' => round((float)$row['cost'], 2),
                    'days' => isset($row['days']) && $row['days'] !== null
                        ? (int)$row['days'] : null,
                    'days_max' => isset($row['days_max']) && $row['days_max'] !== null
                        ? (int)$row['days_max'] : null,
                    'code' => (string)$code,
                    'terminal' => $terminal,
                ];
            }
        }
        usort($rates, static fn($a, $b) => $a['cost'] <=> $b['cost']);
        $warnings = $defaults['warnings'];
        foreach ($debug as $line) {
            $line = trim((string)$line);
            // Surface only actionable rating problems, not Elite's
            // internal packaging/method debug chatter.
            if ($line === '' || preg_match('/key|token|password|secret/i', $line)) continue;
            if (!preg_match('/failed|no connected|not configured|missing|skipped|unavailable|no .* rate/i', $line)) continue;
            $warnings[] = $line;
        }
        $error = '';
        if ($rates === []) {
            $error = 'No ' . ($type === 'ship_parcel' ? 'parcel' : 'freight')
                . ' rates came back for that shipment. Check the weight, '
                . 'packages/pallets, ships-from and destination, or type '
                . 'the amount manually. Nothing was booked.';
        }
        return [$rates, $error, array_values(array_unique($warnings)), $summary];
    }

    private static function parcelPackages(array $defaults, array $input,
        float $totalWeight): array
    {
        $count = (int)($input['package_count'] ?? 0);
        $dims = [(float)($input['pkg_length'] ?? 0),
            (float)($input['pkg_width'] ?? 0),
            (float)($input['pkg_height'] ?? 0)];
        $weightOverridden = abs($totalWeight - $defaults['total_weight']) > 0.01;
        $dimsOverridden = min($dims) > 0
            && (abs($dims[0] - $defaults['dims'][0]) > 0.01
                || abs($dims[1] - $defaults['dims'][1]) > 0.01
                || abs($dims[2] - $defaults['dims'][2]) > 0.01);
        if (!$weightOverridden && !$dimsOverridden
            && ($count <= 0 || $count === $defaults['package_count'])) {
            return $defaults['packages'];
        }
        if ($count <= 0) $count = max(1, $defaults['package_count']);
        $count = min(200, $count);
        if (min($dims) <= 0) $dims = $defaults['dims'];
        $packages = [];
        for ($i = 0; $i < $count; $i++) {
            $packages[] = [
                'weight' => round(max(0.01, $totalWeight / $count), 4),
                'length' => $dims[0],
                'width' => $dims[1],
                'height' => $dims[2],
                'units' => 1,
            ];
        }
        return $packages;
    }

    private static function freightLines(array $defaults, array $input,
        float $totalWeight): array
    {
        $lines = $defaults['lines'];
        $scale = $defaults['total_weight'] > 0
            ? $totalWeight / $defaults['total_weight'] : 1.0;
        $dims = [(float)($input['pkg_length'] ?? 0),
            (float)($input['pkg_width'] ?? 0),
            (float)($input['pkg_height'] ?? 0)];
        $dimsOverridden = min($dims) > 0
            && (abs($dims[0] - $defaults['pallet_dims'][0]) > 0.01
                || abs($dims[1] - $defaults['pallet_dims'][1]) > 0.01
                || abs($dims[2] - $defaults['pallet_dims'][2]) > 0.01);
        foreach ($lines as &$line) {
            $line['unit_weight'] = round($line['unit_weight'] * $scale, 4);
            if ($dimsOverridden) {
                // Staff-entered pallet size wins over the product's
                // freight dimensions; class still rides in the
                // calculator config, description stays the model.
                $line['pid'] = 0;
                $line['length'] = $dims[0];
                $line['width'] = $dims[1];
                $line['height'] = $dims[2];
            }
        }
        unset($line);
        $pallets = (int)($input['pallet_count'] ?? 0);
        if ($pallets > 0 && $pallets !== $defaults['pallets']
            && $pallets <= 100 && $lines !== []) {
            // Staff pallet count wins: split the heaviest line
            // across the pallets left after other heavy lines'
            // own pallets, so Elite's pallet math (which
            // consolidates light riders onto the heaviest line)
            // lands on the requested count. Riders stay riders.
            $mainIdx = 0;
            foreach ($lines as $i => $line) {
                if ($line['total_weight']
                    > $lines[$mainIdx]['total_weight']) {
                    $mainIdx = $i;
                }
            }
            $otherPallets = 0;
            foreach ($lines as $i => $line) {
                if ($i !== $mainIdx) {
                    $otherPallets += (int)($line['pallets'] ?? 0);
                }
            }
            $mainPallets = max(1, $pallets - $otherPallets);
            $main = $lines[$mainIdx];
            $mainWeight = (float)$main['unit_weight']
                * (int)$main['units'];
            $unitsEach = max(1, (int)ceil($main['units'] / $mainPallets));
            $out = [];
            foreach ($lines as $i => $line) {
                if ($i !== $mainIdx) { $out[] = $line; continue; }
                for ($k = 0; $k < $mainPallets; $k++) {
                    $part = $main;
                    $part['units'] = $unitsEach;
                    $part['quantity'] = $main['quantity'] / $mainPallets;
                    $part['unit_weight'] = round(
                        $mainWeight / $mainPallets / $unitsEach, 4);
                    $part['total_weight'] = round(
                        $mainWeight / $mainPallets, 2);
                    $out[] = $part;
                }
            }
            return $out;
        }
        return $lines;
    }
}
