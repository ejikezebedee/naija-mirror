<?php

namespace App\Services\Shop\Care;

use App\Mail\TicketAlert;
use App\Mail\TicketNews;
use App\Models\Setting;
use App\Models\ShopCareFile;
use App\Models\ShopOrder;
use App\Models\ShopTicket;
use App\Models\ShopTicketMessage;
use App\Models\User;
use App\Services\Comments\CommentGuard;
use App\Support\ShopSwitch;
use App\Support\Tables;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Messages of buyers and our answers. The buyer writes on this site, through the order's address or the link in our email;
 * no mailbox is read. The ticket's row is locked before anything about it changes, and emails leave after everything is saved.
 */
final class Tickets
{
    /** Setting: the hours the owner typed. */
    public const TIMES = 'shop.care';

    /** So many "we got it" emails for one address in an hour: anybody can type any address into a form. */
    private const MAILS = 3;

    public function __construct(private readonly CareFiles $files) {}

    /** False between the start of a new release and its database change. */
    public static function ready(): bool
    {
        return Tables::ready('shop_ready_answers');
    }

    public static function isOpen(): bool
    {
        return ShopSwitch::Tickets->isOn() && self::ready();
    }

    /** @return array{first_hours: int|null, solve_hours: int|null} */
    public static function times(): array
    {
        return array_replace(['first_hours' => null, 'solve_hours' => null], (array) Setting::get(self::TIMES, []));
    }

    /** The order somebody means, only when the email address fits it too. */
    public static function orderOf(string $number, string $email): ?ShopOrder
    {
        $number = strtolower(trim($number, " \t\n\r#"));
        $found = preg_match('/^[0-9a-f]{8}$/', $number) === 1 ? ShopOrder::query()->where('uuid', 'like', $number.'-%')->where('email_hash', app(CommentGuard::class)->emailHash($email))->where('status', '!=', ShopOrder::PENDING)->limit(2)->get() : collect();

        return $found->count() === 1 ? $found->first() : null;
    }

    /**
     * @param  array{email: string, name?: string|null, subject: string, source: string, order_id?: int|null, return_id?: int|null}  $about
     * @param  array<int, UploadedFile>  $photos
     * @param  string  $form  made with the form: the same one again opens nothing new
     * @param  User|null  $user  somebody of us, when we write first
     */
    public function open(array $about, string $words, array $photos, string $form, ?User $user = null): ShopTicket
    {
        $hash = app(CommentGuard::class)->emailHash($about['email']);
        $lately = ShopTicket::query()->where('email_hash', $hash)->where('created_at', '>=', now()->subHour())->count();
        [$ticket, $new] = $this->withPhotos($photos, fn (array $files): array => DB::transaction(function () use ($about, $hash, $words, $files, $form, $user): array {
            $same = ShopTicketMessage::query()->where('form', $form)->lockForUpdate()->first();
            if ($same !== null) {
                return [ShopTicket::query()->findOrFail($same->ticket_id), false];
            }
            $ticket = ShopTicket::query()->create(['uuid' => (string) Str::uuid(), 'number' => ShopTicket::freeNumber(), 'email_hash' => $hash, 'email' => $about['email'], 'name' => $about['name'] ?? null, 'subject' => $about['subject'], 'order_id' => $about['order_id'] ?? null, 'return_id' => $about['return_id'] ?? null,
                'source' => $about['source'], 'status' => $user === null ? ShopTicket::NEW : ShopTicket::WAITING, 'priority' => 'normal', 'user_id' => $user?->id, 'opened_at' => now(), 'first_answer_at' => $user === null ? null : now(), 'last_message_at' => now()]);
            $this->add($ticket, $user === null ? ShopTicketMessage::CUSTOMER : ShopTicketMessage::STAFF, $words, $files, $form, $user);

            return [$ticket, true];
        }, 3));
        if ($new && $user !== null) {
            $this->tell($ticket, 'answer', $words);
        } elseif ($new) {
            if ($lately < self::MAILS) {
                $this->tell($ticket, 'got');
            }
            $this->alert($ticket, 'A buyer wrote to the shop.');
        }

        return $ticket;
    }

    /**
     * @param  array<int, UploadedFile>  $photos
     * @return bool false when it is saved, but our email to the buyer did not leave
     */
    public function write(ShopTicket $ticket, string $kind, string $words, array $photos, string $form, ?User $user = null): bool
    {
        $new = $this->withPhotos($photos, fn (array $files): array => DB::transaction(function () use ($ticket, $kind, $words, $files, $form, $user): array {
            $locked = ShopTicket::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            if (ShopTicketMessage::query()->where('form', $form)->lockForUpdate()->exists()) {
                return [$locked, false];
            }
            $this->add($locked, $kind, $words, $files, $form, $user);
            $locked->update(match ($kind) {
                ShopTicketMessage::STAFF => ['status' => ShopTicket::WAITING, 'first_answer_at' => $locked->first_answer_at ?? now(), 'user_id' => $locked->user_id ?? $user?->id, 'solved_at' => null, 'last_message_at' => now()],
                ShopTicketMessage::CUSTOMER => ['status' => $locked->status === ShopTicket::NEW ? ShopTicket::NEW : ShopTicket::OPEN, 'last_message_at' => now()] + ($locked->status === ShopTicket::SOLVED ? $this->again() : []),
                default => [],
            });

            return [$locked, true];
        }, 3))[1];
        $ticket->refresh();
        if ($new && $kind === ShopTicketMessage::STAFF) {
            return $this->tell($ticket, 'answer', $words);
        }
        if ($new && $kind === ShopTicketMessage::CUSTOMER) {
            $this->alert($ticket, 'A buyer wrote again.');
        }

        return true;
    }

    /** State, priority and the person in charge, by one of us. */
    public function change(ShopTicket $ticket, string $status, string $priority, ?int $userId): void
    {
        $solved = DB::transaction(function () use ($ticket, $status, $priority, $userId): bool {
            $locked = ShopTicket::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            $solved = $status === ShopTicket::SOLVED && $locked->status !== ShopTicket::SOLVED;
            $locked->update(['status' => $status, 'priority' => $priority, 'user_id' => $userId] + ($solved ? ['solved_at' => now()] : ($status !== ShopTicket::SOLVED && $locked->status === ShopTicket::SOLVED ? $this->again() : [])));

            return $solved && $locked->was_solved === null;
        }, 3);
        $ticket->refresh();
        if ($solved) {
            $this->tell($ticket, 'solved');
        }
    }

    /** The buyer's answer to "Was this solved?". Once; a no opens it again. */
    public function solved(ShopTicket $ticket, bool $yes): bool
    {
        $done = DB::transaction(function () use ($ticket, $yes): bool {
            $locked = ShopTicket::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            if (! $locked->asksWhetherSolved()) {
                return false;
            }
            $locked->update(['was_solved' => $yes] + ($yes ? [] : ['status' => ShopTicket::OPEN] + $this->again()));

            return true;
        }, 3);
        $ticket->refresh();
        if ($done && ! $yes) {
            $this->alert($ticket, 'A buyer says that this is not solved.');
        }

        return $done;
    }

    /** Once an hour: what waits for us longer than the owner's hours is moved up, and the office gets one email about it. */
    public function escalate(): void
    {
        $times = self::times();
        if (! self::ready() || array_filter($times) === []) {
            return;
        }
        $late = ShopTicket::query()->whereIn('status', [ShopTicket::NEW, ShopTicket::OPEN])->whereNull('escalated_at')->where(function ($q) use ($times): void {
            if ($times['first_hours'] !== null) {
                $q->orWhere(fn ($first) => $first->whereNull('first_answer_at')->where('created_at', '<=', now()->subHours($times['first_hours'])));
            }
            if ($times['solve_hours'] !== null) {
                $q->orWhere('opened_at', '<=', now()->subHours($times['solve_hours']));
            }
        });
        foreach ($late->pluck('id') as $id) {
            $ticket = DB::transaction(function () use ($id): ?ShopTicket {
                $locked = ShopTicket::query()->whereKey($id)->lockForUpdate()->first();
                if ($locked === null || $locked->escalated_at !== null || ! in_array($locked->status, [ShopTicket::NEW, ShopTicket::OPEN], true)) {
                    return null;
                }
                $locked->update(['escalated_at' => now(), 'priority' => $locked->priority === 'urgent' ? 'urgent' : 'high']);

                return $locked;
            }, 3);
            if ($ticket !== null) {
                $this->alert($ticket, 'A buyer waits longer than the hours you wrote.');
            }
        }
    }

    /** 13 months after the last message everything of it goes. */
    public function prune(): void
    {
        if (self::ready()) {
            $this->delete(ShopTicket::query()->where('last_message_at', '<', now()->subMonthsNoOverflow(13))->pluck('id')->all());
        }
    }

    public function forgetBuyer(string $emailHash): void
    {
        if (self::ready()) {
            $this->delete(ShopTicket::query()->where('email_hash', $emailHash)->pluck('id')->all());
        }
    }

    /**
     * For the download in their account. What we wrote only for each other is not in it; that is asked for with the privacy form.
     *
     * @return list<array<string, mixed>>
     */
    public static function exported(string $emailHash): array
    {
        return ! self::ready() ? [] : ShopTicket::query()->with(['talk.photos', 'order'])->where('email_hash', $emailHash)->orderBy('id')->get()->map(fn (ShopTicket $t) => [
            'number' => $t->number, 'order' => $t->order?->number(), 'email' => $t->email, 'name' => $t->name, 'subject' => $t->subject, 'status' => $t->status, 'you_said_it_was_solved' => $t->was_solved,
            'messages' => $t->talk->map(fn (ShopTicketMessage $m) => ['from' => $m->kind === ShopTicketMessage::CUSTOMER ? 'you' : 'us', 'on' => $m->created_at->toAtomString(), 'text' => $m->body, 'photos' => $m->photos->count()])->all(),
        ])->values()->all();
    }

    /** @param  list<int>  $tickets */
    private function delete(array $tickets): void
    {
        foreach (array_chunk($tickets, 200) as $some) {
            $this->files->delete(ShopCareFile::query()->whereIn('message_id', ShopTicketMessage::query()->whereIn('ticket_id', $some)->select('id'))->get());
            ShopTicket::query()->whereKey($some)->delete();
        }
    }

    /** What changes when a solved one is opened again: the clock starts anew. @return array<string, mixed> */
    private function again(): array
    {
        return ['solved_at' => null, 'opened_at' => now(), 'escalated_at' => null];
    }

    /** @param  list<ShopCareFile>  $files */
    private function add(ShopTicket $ticket, string $kind, string $words, array $files, string $form, ?User $user): void
    {
        $message = $ticket->messages()->create(['form' => $form, 'kind' => $kind, 'body' => $words, 'user_id' => $user?->id]);
        $this->files->keep($files, ['message_id' => $message->id]);
    }

    /**
     * @param  array<int, UploadedFile>  $photos
     * @param  callable(list<ShopCareFile>): array{0: ShopTicket, 1: bool}  $save
     * @return array{0: ShopTicket, 1: bool}
     */
    private function withPhotos(array $photos, callable $save): array
    {
        $files = $this->files->take($photos);
        try {
            $saved = $save($files);
        } catch (Throwable $e) {
            $this->files->discard($files);
            throw $e;
        }
        if (! $saved[1]) {
            $this->files->discard($files);
        }

        return $saved;
    }

    private function tell(ShopTicket $ticket, string $what, ?string $answer = null): bool
    {
        try {
            Mail::to($ticket->email)->send(new TicketNews($ticket, $what, $answer));

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    private function alert(ShopTicket $ticket, string $what): void
    {
        $to = $ticket->user?->is_active === true ? $ticket->user->email : (Setting::get('shop.notify_email') ?? Setting::get('notifications.enquiries_email'));
        if (is_string($to)) {
            rescue(fn () => Mail::to($to)->send(new TicketAlert($ticket, $what)));
        }
    }
}
