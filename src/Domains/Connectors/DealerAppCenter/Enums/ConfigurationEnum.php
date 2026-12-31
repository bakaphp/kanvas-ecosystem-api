<?php

declare(strict_types=1);

namespace Kanvas\Connectors\DealerAppCenter\Enums;

enum ConfigurationEnum: string
{
    /**
     * App-level config key holding the cloud-sync setup as a JSON blob:
     *
     *   {
     *     "key": "<shared secret>",
     *     "id":  "<shared identifier>",
     *     "ftps": [
     *       { "host": "...", "username": "...", "password": "...", "port": 22 }
     *     ]
     *   }
     *
     * The receiver job validates the inbound `key` + `id` body fields against
     * the configured pair and pulls inventory CSVs from each FTP listed.
     */
    case CLOUD_SYNC = 'dealer_app_center_cloud_sync';

    /**
     * App-level base URL dealer-api serves vehicle photos from (its VEHICLE_MEDIA_URL); a photo's
     * URL is this + `vehicle_media.dir` + '/' + name + ext.
     */
    case VEHICLE_MEDIA_URL = 'dealer_app_center_vehicle_media_url';

    /**
     * Company-level, off by default: the vehicle import also lists active vehicles with no real photo.
     */
    case LIST_VEHICLES_WITHOUT_PHOTOS = 'dealer_app_center_list_vehicles_without_photos';

    /**
     * Company-level, off by default: the vehicle import also lists active vehicles with no price, at 0.
     * `index_product_must_have_price` on the same company still keeps those out of the search index.
     */
    case LIST_VEHICLES_WITHOUT_PRICE = 'dealer_app_center_list_vehicles_without_price';
}
