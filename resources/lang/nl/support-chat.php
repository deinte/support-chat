<?php

declare(strict_types=1);

return [
    // Widget (elke tekst is te overschrijven via `support-chat.copy`).
    'bubble_label' => 'Chat met ons',
    'greeting' => 'Hallo! Waarmee kunnen we helpen?',
    'online' => 'Online',
    'away' => 'Afwezig',
    'reachable' => 'Krijgt een melding',
    'close' => 'Chat sluiten',
    'dismiss' => 'Sluiten',
    'send' => 'Versturen',
    'placeholder' => 'Schrijf een bericht…',
    'you' => 'Jij',
    'mailed' => 'ook gemaild',
    'unread' => ':count ongelezen berichten',
    'email_label' => 'Je e-mailadres',
    'email_placeholder' => 'jij@voorbeeld.be',
    'email_hint' => 'Een mailtje als we antwoorden en je hier niet meer bent? Laat je e-mailadres achter.',
    'email_save' => 'Opslaan',
    'email_saved' => 'Bedankt, we mailen je wanneer we antwoorden.',
    'reply_time_notice' => 'Een antwoord kan wat langer duren. We mailen je het antwoord.',
    'reply_time_notice_no_email' => 'Een antwoord kan wat langer duren. Laat je e-mailadres achter, dan sturen we je het antwoord.',
    'privacy_note' => 'Je berichten worden bewaard om je vraag te beantwoorden.',
    'privacy_link' => 'Privacy',
    'error_generic' => 'Er ging iets mis. Probeer het opnieuw.',
    'retry' => 'Opnieuw proberen',
    'quick_replies_label' => 'Voorgestelde vragen',
    'closed_notice' => 'Dit gesprek is afgesloten. Stuur een bericht om een nieuw gesprek te starten.',

    // API-fouten.
    'error_validation' => 'Controleer je bericht.',
    'error_rate_limited' => 'Je stuurt erg snel berichten. Wacht even.',
    'error_slack' => 'Je bericht kon nu niet worden afgeleverd. Probeer het zo opnieuw, of mail ons.',
    'error_no_conversation' => 'Stuur eerst een bericht.',

    // Slack (voor het team).
    'slack_visitor_name' => ':name (bezoeker)',
    'slack_anonymous' => 'Anonieme bezoeker',
    'slack_page' => 'Pagina',
    'slack_device' => 'Toestel',
    'slack_admin_link' => 'Openen in beheer',
    'slack_email' => 'De bezoeker liet een e-mailadres achter: :email',
    'slack_closed' => 'Gesprek afgesloten. Het volgende bericht van de bezoeker start een nieuwe thread.',
    'slack_staff_reply' => ':name antwoordde buiten Slack:',
    'slack_identified' => 'De bezoeker logde in:',
    'slack_via_mail_link' => 'Niet ingelogd: verstuurd via de link in de mail',

    // Opvolgmail.
    'mail_subject' => 'Nieuw antwoord van :name',
    'mail_greeting' => 'Hallo,',
    'mail_greeting_named' => 'Hallo :name,',
    'mail_intro' => ':name heeft je vraag beantwoord:',
    'mail_action' => 'Verder chatten',
    'mail_footer' => 'Deze link blijft :days dagen geldig. Je kan ook antwoorden in de chat op onze website.',

    // Verlopen link.
    'expired_title' => 'Deze link is verlopen',
    'expired_body' => 'De link om verder te chatten is niet meer geldig. Open de chat op de website om ons een nieuw bericht te sturen.',
    'expired_action' => 'Naar de website',
];
