<?php

namespace App\Support;

/**
 * The "sizes" attribute for each image slot of the public pages (audit brief P1 item 9), matching the grid in
 * public/assets/site.css: the page is at most 1320 px wide with 36 px side margins, 16 px on phones (720 px and
 * narrower); the card row has four columns, two up to 1000 px and one on phones. The browser uses it to pick the
 * smallest derived width (config media.widths) that is sharp on the reader's screen.
 */
final class ImageSizes
{
    /** The front page's cover story: the whole page width (network.css). */
    public const HERO = '(min-width: 1352px) 1280px, (min-width: 721px) calc(100vw - 72px), 100vw';

    /** A card in the four-column row (also the section and author grids). */
    public const CARD = '(min-width: 1001px) 300px, (min-width: 721px) 45vw, calc(100vw - 32px)';

    /** A product of the shop (.product-grid in network.css): four columns, two up to 1000 px, and also two on phones. */
    public const PRODUCT = '(min-width: 1352px) 302px, (min-width: 1001px) calc(25vw - 36px), (min-width: 721px) calc(50vw - 48px), calc(50vw - 23px)';

    /** A card in the front page's Nigeria & South East row: a 112 px thumbnail on phones (site.css). */
    public const DESK = '(min-width: 1001px) 300px, (min-width: 721px) 45vw, 112px';

    /** The image of the first story beside a lead. */
    public const SIDE = '(min-width: 1001px) 400px, (min-width: 721px) 30vw, 112px';

    /** A wide picture that fills the square of a football card: 16:9, so it is drawn 1.78 times as wide as the square. */
    public const CARD_WIDE_IN_SQUARE = '(min-width: 1001px) 540px, (min-width: 721px) 80vw, calc(178vw - 57px)';

    /** The newest story of the football front page: a square beside the text, or a wide picture. */
    public const FOOTBALL_LEAD = '(min-width: 1352px) 630px, (min-width: 721px) 48vw, calc(100vw - 32px)';

    /** An upright football photo as the big story of the home page or a section: whole beside the text, a square on smaller screens. */
    public const LEAD_UPRIGHT = '(min-width: 1001px) 480px, (min-width: 721px) 48vw, 100vw';

    public const FOOTBALL_LEAD_WIDE = '(min-width: 1352px) 790px, (min-width: 721px) 60vw, calc(100vw - 32px)';

    /** The lead story's image in a lead block. */
    public const LEAD = '(min-width: 1001px) 500px, (min-width: 721px) 55vw, calc(100vw - 32px)';
}
