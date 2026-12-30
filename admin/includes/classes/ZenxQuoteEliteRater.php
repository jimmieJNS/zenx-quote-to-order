<?php
/**
 * zenX Quote-to-Order — Elite Shipper rating bridge (admin only).
 *
 * Loaded only after zenX Elite Shipper's own shipping module class
 * is present, so Quote-to-Order keeps working (with a clear
 * "rating unavailable" message) on stores without Elite. All
 * rating itself is Elite's: parcel via its ShipStation/direct
 * carrier methods, freight via its freight calculator (ShipStation
 * freight or Freightquote, per Elite's Rate Source switch).
 * Quote only — nothing is booked and no label is bought.
 */
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}
class ZenxQuoteEliteRater extends zenxeliteshipper
{
    /** Elite freight rating (protected in Elite; exposed for quotes). */
    public function quoteFreight(array $method, array $region, array $group,
        array $dest, array $row, array $json, array &$debug): array
    {
        return $this->freightCarrierRates($method, $region, $group, $dest,
            $row, $json, $debug);
    }
}
