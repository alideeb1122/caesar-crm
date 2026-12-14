<?php

return [
    /*
     * ARGO-INCIDENT-TICKETS (D-288): each RESERVATIONS head sends tickets from their own corporate mailbox on the company
     * mail server, never through the CRM's global mailer. The server, ports and implicit TLS are fixed here, not taken from
     * the environment, and certificates are always verified. Sending, Sent copies and mailbox connections are off by default:
     * enabling needs ARGO_MAIL_ENABLED=true in the host environment only, after the Staging checks in ARGO_INCIDENT_TICKETS.md.
     * Mailbox passwords are typed by each head and stored encrypted with APP_KEY; none belongs in the environment or the repository.
     */
    'mail' => [
        'enabled' => env('ARGO_MAIL_ENABLED', false) === true,
        'host' => 'mail.caesar-road.com',
        'smtp_port' => 465,
        'imap_port' => 993,
        // A head's mailbox username is their verified CRM email, which must be an address of this domain.
        'domain' => 'caesar-road.com',
        // Seconds per network read; below the identity lease, so an abandoned claim always reads as unknown in time.
        'timeout' => 30,
    ],
];
