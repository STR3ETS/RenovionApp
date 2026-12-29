<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Een mail uit de outbox (zie App\Os\Outbox): offerte, factuur, herinnering,
 * prijsaanvraag, werkbon ... De inhoud is platte tekst uit de app; de opmaak
 * (huisstijl, knop, voet met bedrijfsgegevens) maakt deze mail.
 */
class OutboxMail extends Mailable
{
    /**
     * @param  array{aanhef: string, kop: string, tekst: list<string>, knop: ?array{label: string, url: string}, groet: list<string>, vorm: string}  $content
     * @param  array{naam: string, adres: string, tel: string, mail: string, kvk: string}  $house
     * @param  list<array{path?: string, data?: string, name: string, mime: string}>  $files  bijlagen uit de privé-opslag (path) of net gemaakt (data)
     */
    public function __construct(
        public string $onderwerp,
        public array $content,
        public array $house,
        public ?string $reply = null,
        public array $files = [],
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), (string) config('services.renovion.mail_name', 'Renovion Groep BV')),
            replyTo: array_filter([$this->reply]),
            subject: $this->onderwerp,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.outbox',
            text: 'mail.outbox-text',
            with: ['c' => $this->content, 'h' => $this->house, 'onderwerp' => $this->onderwerp],
        );
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        return array_map(fn ($f) => (isset($f['data']) ? Attachment::fromData(fn () => $f['data'], $f['name']) : Attachment::fromStorageDisk('local', $f['path'])->as($f['name']))->withMime($f['mime']), $this->files);
    }
}
