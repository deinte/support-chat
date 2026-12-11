<?php

declare(strict_types=1);

return [
    // Widget (override any of these through `support-chat.copy`).
    'bubble_label' => 'Chat with us',
    'greeting' => 'Hi! How can we help?',
    'online' => 'Online',
    'away' => 'Away',
    'reachable' => 'Gets notified',
    'close' => 'Close chat',
    'dismiss' => 'Dismiss',
    'send' => 'Send',
    'placeholder' => 'Write a message…',
    'you' => 'You',
    'mailed' => 'also emailed',
    'unread' => ':count unread messages',
    'email_label' => 'Your email address',
    'email_placeholder' => 'you@example.com',
    'email_hint' => 'Want an email when we reply and you are no longer here? Leave your address.',
    'email_save' => 'Save',
    'email_saved' => 'Thanks, we will email you when we reply.',
    'reply_time_notice' => 'It may take a little longer to reply. We will email you the answer.',
    'reply_time_notice_no_email' => 'It may take a little longer to reply. Leave your email and we will send you the answer.',
    'privacy_note' => 'Your messages are stored to answer your question.',
    'privacy_link' => 'Privacy',
    'error_generic' => 'Something went wrong. Please try again.',
    'retry' => 'Try again',
    'quick_replies_label' => 'Suggested questions',
    'closed_notice' => 'This conversation is closed. Send a message to start a new one.',

    // API errors.
    'error_validation' => 'Please check your message.',
    'error_rate_limited' => 'You are sending messages very quickly. Please wait a moment.',
    'error_slack' => 'Your message could not be delivered right now. Please try again in a moment, or email us.',
    'error_no_conversation' => 'Send a message first.',

    // Slack (staff-facing).
    'slack_visitor_name' => ':name (visitor)',
    'slack_anonymous' => 'Anonymous visitor',
    'slack_page' => 'Page',
    'slack_device' => 'Device',
    'slack_admin_link' => 'Open in admin',
    'slack_email' => 'The visitor left an email address: :email',
    'slack_closed' => 'Conversation closed. The visitor\'s next message starts a new thread.',
    'slack_staff_reply' => ':name replied outside Slack:',
    'slack_identified' => 'The visitor signed in:',
    'slack_via_mail_link' => 'Not signed in: sent through the link in the email',

    // Fallback mail.
    'mail_subject' => 'New reply from :name',
    'mail_greeting' => 'Hi,',
    'mail_greeting_named' => 'Hi :name,',
    'mail_intro' => ':name replied to your question:',
    'mail_action' => 'Continue the chat',
    'mail_footer' => 'This link stays valid for :days days. You can also reply in the chat on our website.',

    // Expired continue link.
    'expired_title' => 'This link has expired',
    'expired_body' => 'The link to continue the chat is no longer valid. Open the chat on the website to send us a new message.',
    'expired_action' => 'Go to the website',
];
