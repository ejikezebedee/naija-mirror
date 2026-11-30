A new message has arrived through the contact form.

Subject area: {{ $enquiry->categoryLabel() }}
Reference: {{ $enquiry->reference }}
Received: {{ $enquiry->created_at->setTimezone(config('site.display_timezone'))->format('j F Y, H:i T') }}

Read and handle it in the newsroom (sign-in required):
{{ $inboxUrl }}

For privacy, the message itself is not included in this email.

{{ config('app.name') }}
