<?php

namespace App\Services\Shop\Channels;

/** The files this site can make, with the column names each of these sites documents for its product lists. */
enum ChannelKind: string
{
    case Google = 'google';

    case Meta = 'meta';

    case Tiktok = 'tiktok';

    case Pinterest = 'pinterest';

    case List = 'list';

    public function label(): string
    {
        return match ($this) {
            self::Google => 'Google Shopping and YouTube',
            self::Meta => 'Facebook, Instagram and WhatsApp',
            self::Tiktok => 'TikTok',
            self::Pinterest => 'Pinterest',
            self::List => 'A plain list for anybody else',
        };
    }

    /** What the owner does with the address. */
    public function help(): string
    {
        return match ($this) {
            self::Google => 'For your account in Google Merchant Center: add a product source there and give it this address.',
            self::Meta => 'For your catalogue in Meta Commerce Manager: add a data feed there and give it this address.',
            self::Tiktok => 'For your catalogue in TikTok Ads Manager: add products by a data feed there and give it this address.',
            self::Pinterest => 'For your business account on Pinterest: add a data source under Catalogues and give it this address.',
            self::List => 'For a partner or a price comparison site, or to open in a spreadsheet.',
        };
    }

    public function isXml(): bool
    {
        return $this === self::Google;
    }

    /** What the file calls each fact. Same order in every line. @return array<string, string> our name => theirs */
    public function columns(): array
    {
        $all = ['id', 'item_group_id', 'title', 'description', 'availability', 'condition', 'price', 'link', 'image_link', 'additional_image_link', 'brand', 'gtin', 'color', 'size'];

        return array_replace(array_combine($all, $all), $this === self::Tiktok ? ['id' => 'sku_id'] : []);
    }
}
