<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminActivity;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Services\Panel\PanelSettingsService;
use App\Services\Support\TicketAttachmentService;
use App\Services\Support\TicketService;
use App\Services\Telegram\WebAppAuthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The support ticket list, its thread view and the admin's answer.
 *
 * Port of the fork's tickets/index.php. Its behaviour is kept: the list
 * filters by status (and searches the subject and the chat id), the reply
 * form posts back to the same page and an admin reply turns the ticket
 * ANSWERED; the status select and the close button move it OPEN /
 * ANSWERED / CLOSED, and every change stamps the row's `updated_at` — the
 * column the list orders by.
 *
 * Role split follows the fork: an Editor opens the list and reads threads,
 * only an Admin replies, re-statuses or closes. A reply writes an
 * admin_activity row — the fork's «who did what» trail.
 */
class AdminTicketController extends Controller
{
    public function __construct(
        private readonly TicketService $tickets,
        private readonly TicketAttachmentService $attachments,
        private readonly WebAppAuthService $webAppAuth,
    ) {}

    public function index(Request $request): View
    {
        $search = trim((string) $request->query('search', ''));
        $status = strtoupper((string) $request->query('status', 'ALL'));

        if (! in_array($status, TicketService::STATUSES, true)) {
            $status = 'ALL';
        }

        $query = Ticket::query()
            ->withCount('messages')
            ->orderByDesc('updated_at')
            ->orderByDesc('id');

        if ($status !== 'ALL') {
            $query->where('status', $status);
        }

        if ($search !== '') {
            // One group so the search stays under the status filter — an
            // orWhere outside it would leak the other status's rows.
            $query->where(function ($q) use ($search): void {
                $q->where('subject', 'like', "%{$search}%")
                    ->orWhere('chat_id', 'like', "%{$search}%");
            });
        }

        $tickets = $query->paginate(30)->withQueryString();

        return view('admin.tickets.index', [
            'appName' => app(PanelSettingsService::class)->appName(),
            'tickets' => $tickets,
            'openCount' => $this->tickets->openCount(),
            'search' => $search,
            'status' => $status,
            'statuses' => TicketService::STATUSES,
        ]);
    }

    /**
     * The thread of one ticket: messages oldest first plus the reply form.
     */
    public function show(Request $request, Ticket $ticket): View
    {
        $this->tickets->thread($ticket);

        return view('admin.tickets.show', [
            'appName' => app(PanelSettingsService::class)->appName(),
            'ticket' => $ticket,
            'messageAttachments' => $ticket->messages->mapWithKeys(function ($message): array {
                $metadata = $this->attachments->descriptor($message->attachment);

                return [$message->id => $metadata === null ? null : [
                    'name' => $metadata['name'],
                    'type' => $metadata['type'],
                    'url' => route('admin.tickets.attachment', ['ticket' => $message->ticket_id, 'message' => $message->id]),
                ]];
            })->all(),
        ]);
    }

    /**
     * Append the admin's answer to the thread and mark the ticket ANSWERED.
     */
    public function reply(Request $request, Ticket $ticket): RedirectResponse
    {
        $data = $request->validate([
            'message' => ['nullable', 'string', 'max:4000'],
            'attachment' => ['nullable', 'file', 'max:10240'],
        ]);

        $attachment = null;
        $upload = $request->file('attachment');
        if ($upload !== null) {
            try {
                $attachment = $this->attachments->storeUpload($upload);
            } catch (\Throwable $exception) {
                return back()->withInput()->with('error', $exception->getMessage());
            }
        }
        $message = trim((string) ($data['message'] ?? ''));
        if ($message === '' && $attachment === null) {
            return back()->withInput()->with('error', 'متن پاسخ یا یک پیوست لازم است.');
        }

        try {
            $this->tickets->reply(
                $ticket,
                'ADMIN',
                (string) ($request->user('admin')?->email ?? 'ادمین پشتیبانی'),
                $message,
                $attachment,
            );
        } catch (\Throwable $exception) {
            if ($attachment !== null) {
                $this->attachments->delete(json_encode($attachment));
            }
            throw $exception;
        }
        $this->tickets->notifyOwnerAdminReply($ticket, $message, $attachment);

        $this->record($request, 'ticket_reply', (string) $ticket->id);

        return back()->with('success', 'پاسخ شما ارسال شد و پیام به کاربر تحویل گردید.');
    }

    public function attachment(Request $request, Ticket $ticket, TicketMessage $message): StreamedResponse
    {
        abort_unless((int) $message->ticket_id === (int) $ticket->id, 404);

        return $this->streamAttachment($message);
    }

    /** Owner download authenticated by Telegram WebApp initData. */
    public function ownerAttachment(Request $request, Ticket $ticket, TicketMessage $message): StreamedResponse
    {
        $viewer = $this->webAppAuth->viewer($request, allowAdmin: false);
        abort_unless($viewer !== null && $viewer['via'] === 'telegram'
            && (string) $ticket->chat_id === $viewer['chat_id'], 403);
        abort_unless((int) $message->ticket_id === (int) $ticket->id, 404);

        return $this->streamAttachment($message);
    }

    private function streamAttachment(TicketMessage $message): StreamedResponse
    {
        try {
            $metadata = $this->attachments->materialize($message);
        } catch (\Throwable $exception) {
            Log::warning('Ticket attachment could not be materialized.', ['exception' => class_basename($exception)]);
            abort(502);
        }
        abort_if($metadata === null, 404);
        $path = $this->attachments->absolutePath($metadata);
        abort_if($path === null, 404);

        return response()->streamDownload(function () use ($path): void {
            $stream = fopen($path, 'rb');
            if ($stream !== false) {
                fpassthru($stream);
                fclose($stream);
            }
        }, $metadata['name'], [
            'Content-Type' => $metadata['mime'],
            'Content-Length' => (string) filesize($path),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Move a ticket between OPEN / ANSWERED / CLOSED from its status select.
     */
    public function status(Request $request, Ticket $ticket): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(TicketService::STATUSES)],
        ]);

        $this->tickets->setStatus($ticket, $data['status']);

        $this->record($request, 'ticket_status', (string) $ticket->id, 'status='.$data['status']);

        return back()->with('success', "وضعیت تیکت به {$data['status']} تغییر یافت.");
    }

    /**
     * Close a ticket — the fork's «بستن تیکت» button.
     */
    public function close(Request $request, Ticket $ticket): RedirectResponse
    {
        $closed = $this->tickets->closeTicket($ticket);

        if ($closed) {
            $this->record($request, 'ticket_close', (string) $ticket->id);

            return back()->with('success', 'تیکت با موفقیت بسته شد.');
        }

        return back()->with('error', 'این تیکت از قبل بسته شده است.');
    }

    /**
     * One row of the activity trail, best effort: the fork logged and moved
     * on, and a logging failure must never fail the admin's real action.
     */
    private function record(Request $request, string $action, string $subjectId, string $details = ''): void
    {
        try {
            AdminActivity::query()->create([
                'admin_email' => $request->user('admin')?->email,
                'admin_id' => $request->user('admin')?->id,
                'action' => $action,
                'subject_type' => 'ticket',
                'subject_id' => $subjectId,
                'details' => $details !== '' ? $details : null,
                'ip' => $request->ip(),
                'created_at' => now(),
            ]);
        } catch (\Throwable) {
            // never block the action over a logging failure
        }
    }
}
