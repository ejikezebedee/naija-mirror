<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Privacy notice: brings the live text (setting "page.privacy", copied from resources/content/pages/privacy.md on
 * 2026-12-03 and editable in Publisher settings) up to date with reader comments, reading statistics, sharing and
 * backups. Each changed paragraph is replaced only where the live text still has the earlier standard wording
 * exactly once, so any paragraph the newsroom has edited is left alone (docs/COMMENTS.md says how to check).
 * Setting::put keeps the previous text in setting_revisions. down() puts back the earlier wording of every paragraph
 * that still has this migration's wording.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->swap(false);
    }

    public function down(): void
    {
        $this->swap(true);
    }

    private function swap(bool $back): void
    {
        if (! Schema::hasTable('settings')) {
            return;
        }
        $current = Setting::query()->find('page.privacy')?->value;
        if (! is_string($current) || $current === '') {
            return;
        }
        $text = str_replace("\r\n", "\n", $current);
        foreach (self::PARAGRAPHS as [$earlier, $now]) {
            [$from, $to] = $back ? [$now, $earlier] : [$earlier, $now];
            if (substr_count($text, $from) === 1 && ($back || ! str_contains($text, $to))) {
                $text = str_replace($from, $to, $text);
            }
        }
        if ($text !== str_replace("\r\n", "\n", $current)) {
            Setting::put('page.privacy', $text);
        }
    }

    /** [earlier standard wording, new standard wording], paragraph by paragraph. */
    private const PARAGRAPHS = [
        [
            <<<'TEXT'
- **Information:** IP address, date and time, page requested, response status, amount of data sent, referring page, browser identification
- **Purpose:** Delivering pages, finding and fixing errors, defending the site against attacks
- **Basis:** Our legitimate interest in running a secure, working website
- **How long:** Web server and application logs have a fixed size limit and are overwritten automatically as new entries arrive
TEXT,
            <<<'TEXT'
- **Information:** IP address, date and time, page requested, response status, amount of data sent, referring page, browser identification
- **Purpose:** Delivering pages, finding and fixing errors, defending the site against attacks
- **Basis:** Our legitimate interest in running a secure, working website
- **How long:** Web server and application logs have a fixed size limit and are overwritten automatically as new entries arrive. Short-lived counters that limit how often an address can use a form or a link are kept in our server's memory store and expire by themselves within a day
TEXT,
        ],
        [
            <<<'TEXT'
- **Information:** For each article, the number of times it was read each day
- **Purpose:** Understanding which reporting is read
- **Basis:** Our legitimate interest in editorial planning
- **How long:** No personal information is stored: we keep only the daily totals
TEXT,
            <<<'TEXT'
- **Information:** Our own small script on each page tells our server which page was opened and the page or campaign link you came from, and whether you read a story to the end, followed a link (for links to other websites, only the website's name), pressed a share button (only which one), played a podcast, signed up for the newsletter or had an advert on screen. To count each reader once a day, our server makes a code from your network (IP) address and browser identification with a random secret that changes every day, is never written to our database and is deleted after two days. Your country is looked up from your network address on our own server (only the country is kept), and the type of device, browser and operating system from your browser identification. Nothing is stored on your device and no cookie is used
- **Purpose:** Understanding which reporting is read and how readers find it, and counting advert views fairly
- **Basis:** Our legitimate interest in editorial planning and in running the website
- **How long:** The daily codes are deleted after two days (the list of who is reading right now after one hour). After that we keep only daily totals, such as the number of readers of a story or from a country, which contain no personal information
TEXT,
        ],
        [
            <<<'TEXT'
- **Information:** The display name you choose, your comment and the same daily-changing pseudonymous code
- **Purpose:** Publishing moderated discussion and preventing abuse
- **Basis:** Our legitimate interest in hosting respectful public discussion
- **How long:** Published comments remain with the article; comments we do not publish are kept in our moderation records. You can ask us to delete yours

We do not use your information for automated decisions or profiling, and we do not sell it.
TEXT,
            <<<'TEXT'
- **Information:** The display name you choose, your comment and the time you sent it. You must give an email address, but we do not keep it: we keep only a code made from it with a secret key. Your network (IP) address is treated the same way: we keep two such codes, one for your address and one for the wider network it belongs to. We also keep a code of the comment's text (to spot the same comment sent twice) and, if your comment waits for a moderator, a short note of why. If you report a comment, we keep the reason you chose and a code of your wider network. These codes let us recognise the same email or network address again, but they do not show the address, and nobody here can read your email or network address from them. We never send you emails
- **Purpose:** Publishing moderated discussion and preventing abuse: recognising a commenter whose earlier comment was published (same email address and same display name), limiting how often comments and reports can be sent, spotting repeated comments and blocking people who break the house rules
- **Basis:** Our legitimate interest in hosting respectful public discussion
- **Who can see it:** Everyone can see published comments, with their display name and time. Our moderators can also see comments that are waiting or were rejected, why a comment is waiting, the reports on it, and how many of the same commenter's comments were published or rejected (matched by the email code). They never see your email or network address
- **How long:** Published comments stay with the article. Comments we do not publish stay in our moderation records. The network codes on comments and reports are deleted automatically after 90 days. The email code and the text code stay with your comment for as long as the comment exists. A ban keeps its email or network code for as long as the ban lasts: a ban with an end date is deleted automatically once it ends, and a ban without an end date lasts until a moderator lifts it. Short-lived counters for the limits, kept under the same codes, expire by themselves within a day. If the form is shown to you again because something needs correcting, what you typed, including your email address, is held in your encrypted session until the form is shown again, and never longer than the session

**How comments are checked.** Our spam checks are written rules that run on our own server; they use no outside service. The form also asks your browser to solve a small puzzle, which runs on your device, stores nothing on it and contacts no other website. Some comments appear at once. Others wait for a moderator, for example a first comment, a comment with more than one link, a comment with words on our review list or something that looks like a phone number or email address, or a comment sent without the browser puzzle. The rules refuse a comment that is sent too often, repeats your own recent comment, contains words on our blocked list, or comes from a new commenter while too many comments are waiting for a moderator; a comment from a banned email address or network is not stored. Once readers on three different networks have reported a comment, it can be hidden automatically until a moderator looks at it. Moderators can publish, reject, hide or delete a comment, close comments on an article, and ban an email code or network code for 1, 7, 30 or 365 days or until the ban is lifted. Every one of these decisions is recorded in our internal audit log with the comment and article numbers, not your name, comment, email or network address.

**Deleting your comments.** You cannot delete a comment yourself. To have your comments deleted, use our [contact form](/contact?category=privacy), choose **Privacy request**, and tell us the article, the display name you used and which comments are yours. A moderator then deletes them permanently. Deleting a comment also deletes the replies under it, including replies written by other readers, and the reports about it.

Apart from the comment rules described above, which only hold, refuse or hide comments and leave every rejection, deletion and ban to a person, we do not use your information for automated decisions. We do not profile you and we do not sell your information.
TEXT,
        ],
        [
            <<<'TEXT'
## Service providers and disclosures
TEXT,
            <<<'TEXT'
## Sharing stories

The share buttons under each story are plain links to WhatsApp, Facebook, X, LinkedIn, Telegram and email: nothing is loaded from those services until you press one, and from then on that service's own privacy notice applies. Short links to our stories (addresses starting with /s/) only forward you to the story; they set no cookie and record nothing beyond the web server records described above.

## Service providers and disclosures
TEXT,
        ],
        [
            <<<'TEXT'
We keep information only as long as described above, taking legal, operational, security and journalistic requirements into account. Connections to the website are encrypted. Access to our newsroom systems is limited to authorised staff, requires two-step verification, and is recorded in an audit log.
TEXT,
            <<<'TEXT'
We keep information only as long as described above, taking legal, operational, security and journalistic requirements into account. Our database is backed up every night and each backup is kept for 14 days, so information we delete can remain in a backup for up to 14 days. Connections to the website are encrypted. Access to our newsroom systems is limited to authorised staff, requires two-step verification, and is recorded in an audit log.
TEXT,
        ],
    ];
};
