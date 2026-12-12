# Reader comments: proposed privacy text

**DRAFT – needs owner approval.** Nothing here is live. The privacy page (`resources/content/pages/privacy.md`) is not
changed by this file. If you approve, this wording replaces the "Reader comments" block on the privacy page.

Written from what the code on branch `feature/reader-comments` actually stores: migration
`database/migrations/2026_12_11_000100_reader_comments.php`, `app/Http/Controllers/Public/CommentController.php`,
`app/Services/Comments/CommentGuard.php`, `app/Services/Comments/CommentRetention.php` and `config/comments.php`.

---

## Proposed wording

### Reader comments (only on stories where comments are open)

**What we keep**

- The name you choose to show and the comment you write. Both are shown in public once a moderator, or our rules, let
  the comment through.
- Your email address is needed to send a comment, but **we do not keep it**. We turn it into a scrambled code that
  cannot be turned back into the address, and keep only that code. It is never shown to anyone, including our
  moderators.
- Your internet (IP) address is treated the same way: we keep only two scrambled codes, one for your connection and
  one for the wider network it belongs to. We never keep the address itself.
- A scrambled code of the comment's text, so we can spot the same comment sent twice.
- If your comment waits for a moderator, a short note of why (for example "first comment" or "contains a link").
- If you report a comment, we keep the reason you picked and a scrambled code of your wider network, so the same
  network cannot report one comment twice.

The form's spam check runs inside your browser and stores nothing on your device.

**Why**

To publish a moderated discussion and stop abuse: to recognise someone whose earlier comment was approved (same email
and same display name), to limit how often comments and reports can be sent, and to block people who break the house
rules.

**Who can see it**

Everyone can see published comments and their display names. Our moderators can see comments that are waiting or
were rejected. Nobody here can see your email or internet address, because we do not have them.

**How we moderate**

Some comments go live at once; others wait for a moderator (for example a first comment, a comment with a link, or a
comment several readers have reported). A comment reported by three readers is hidden until a moderator looks at it.
A moderator can publish, reject, hide or delete a comment, close comments on a story, and ban a commenter by their
email code or network code, for a set number of days or until the ban is lifted. Every moderator decision is written
to our internal audit record, which notes the comment number and the story, not your name, text, email or address.

**How long we keep it**

- Published comments stay with the story. Comments we do not publish stay in our moderation records.
- The internet-address codes on comments and reports are deleted automatically after 90 days.
- The email code stays with your comments for as long as the comments exist.
- If a moderator bans you, the ban keeps your email code or network code for as long as the ban lasts. A ban with an
  end date is deleted automatically once it ends; a ban without an end date lasts until a moderator lifts it.

**How to have your comments deleted**

Use our [contact form](/contact?category=privacy), choose **Privacy request**, and tell us which comments are yours
(the story and the display name you used). We will delete them. Deleting a comment also deletes the replies under it.

---

## Notes for the owner (not part of the public text)

1. **What changed from today's live wording.** The live page says comments keep "the same daily-changing pseudonymous
   code". The new code instead keeps scrambled codes of the email address and of the internet address (the internet
   ones for 90 days), and a ban keeps its code for as long as it lasts. The live text must change before this branch
   is released.
2. **The branch already edits the privacy page.** Commit history on this branch includes a rewritten "Reader comments"
   block in `resources/content/pages/privacy.md` (from earlier work, before this proposal). It says the same things in
   longer form. Choose one: approve this wording (it would replace that block), approve the branch's existing wording,
   or ask for changes. Either way the page must not go live without your yes.
3. **Deleting a comment removes the replies under it**, including replies written by other readers. That is how the
   database is set up (replies are tied to their parent). The proposed text says so.
4. **No self-service delete and no search by email.** Readers cannot delete their own comment, and the newsroom
   screen cannot look up comments by email address. A deletion request is handled by finding the comments from the
   story and display name the reader gives.
5. **Cloudflare Turnstile** (an outside spam check) is built but switched off. If it is ever switched on, the reader's
   internet address would be sent to Cloudflare, and this text would need a new line first.
6. **Closing old stories automatically** is built but off (`COMMENTS_CLOSE_AFTER_DAYS` is 0), so the text does not
   mention it.
7. Short-lived spam counters (how many comments were sent in the last hour, a "this form was already used" mark, a
   24-hour "same text" mark) sit in the site's cache using the same scrambled codes and expire by themselves. They are
   not mentioned in the public text because they hold no new personal information.
