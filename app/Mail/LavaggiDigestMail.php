<?php

namespace App\Mail;

use App\Models\MaintenanceSchedule;
use App\Models\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class LavaggiDigestMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  Collection<int, MaintenanceSchedule>  $schedules  piani scaduti o in scadenza
     * @param  Collection<int, MaintenanceSchedule>  $senzaCadenza  piani che non possono scadere: nessuna cadenza dichiarata
     */
    public function __construct(
        public Tenant $tenant,
        public Collection $schedules,
        public int $days,
        public Collection $senzaCadenza = new Collection,
    ) {}

    /**
     * Le due liste viaggiano nella stessa mail, quindi l'oggetto deve dire
     * quale delle due c'e' dentro: una mail intitolata "3 impianti da
     * lavare" che invece parla di piani senza cadenza viene archiviata
     * senza aprirla (stessa scelta di DeadlineDigestMail).
     */
    public function envelope(): Envelope
    {
        $pezzi = [];

        if ($this->schedules->isNotEmpty()) {
            $pezzi[] = $this->schedules->count().' impianti da lavare';
        }

        if ($this->senzaCadenza->isNotEmpty()) {
            $pezzi[] = $this->senzaCadenza->count() === 1
                ? '1 impianto senza cadenza'
                : $this->senzaCadenza->count().' impianti senza cadenza';
        }

        $coda = $pezzi === [] ? 'niente da programmare' : implode(' e ', $pezzi);

        return new Envelope(subject: "Lavaggi {$this->tenant->name}: {$coda}");
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.lavaggi-digest',
            with: [
                'tenant' => $this->tenant,
                'schedules' => $this->schedules,
                'days' => $this->days,
                'senzaCadenza' => $this->senzaCadenza,
            ],
        );
    }
}
