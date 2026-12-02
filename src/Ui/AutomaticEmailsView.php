<?php

declare(strict_types=1);

namespace Orchestra\Email\Ui;

use Orchestra\Core\Ui\Form;
use Orchestra\Core\Ui\Html;
use Orchestra\Core\Ui\Redirect;
use Orchestra\Email\Automatic\AutomaticEmail;
use Orchestra\Email\EmailDraft;
use Orchestra\Email\EmailService;
use Orchestra\Email\SenderName;

/**
 * The texts of the automatic emails, for the users who may change them, and for administrators the
 * sender name of all emails. Shown on the "Automatic emails" tab of `[orchestra_email]` and in
 * wp-admin; saving posts to {@see AutomaticEmailsController} and {@see SenderNameController}.
 * One email is shown at a time, chosen with `?orchestra_automatic=<ID>` (default: the first).
 */
final class AutomaticEmailsView
{
    public const SELECT_PARAMETER = 'orchestra_automatic';

    public function __construct(private readonly EmailService $email)
    {
    }

    /**
     * @return list<AutomaticEmail>
     */
    public function editable(): array
    {
        return $this->email->automaticEmails()->editableBy(\get_current_user_id());
    }

    /**
     * Whether the current user sees the tab: to change automatic emails or the sender name.
     */
    public function visible(): bool
    {
        return $this->editable() !== [] || \current_user_can(SenderName::CAPABILITY);
    }

    public function render(): string
    {
        $emails = $this->editable();
        $html = \current_user_can(SenderName::CAPABILITY) ? self::senderName() : '';
        if ($emails === []) {
            return $html . Html::empty(\__('There are no automatic emails you may change.', 'orchestra-email'));
        }

        $html .= '<p class="orchestra-muted">' . \esc_html__(
            'The system sends these emails by itself. Members can turn them off in their profile.',
            'orchestra-email'
        ) . '</p>';
        $requested = \is_string($_GET[self::SELECT_PARAMETER] ?? null)
            ? \sanitize_key($_GET[self::SELECT_PARAMETER])
            : '';
        $selected = $emails[0];
        foreach ($emails as $email) {
            if ($email->id === $requested) {
                $selected = $email;
            }
        }
        if (\count($emails) > 1) {
            $html .= $this->selector($emails, $selected);
        }

        return $html . $this->card($selected);
    }

    /**
     * Chooses the email to change. Without JavaScript (or orchestra-core before 0.20), "Show" switches.
     *
     * @param list<AutomaticEmail> $emails
     */
    private function selector(array $emails, AutomaticEmail $selected): string
    {
        $base = \remove_query_arg(self::SELECT_PARAMETER, Redirect::currentUrl());
        // The page's own query, e.g. ?page_id=5&orchestra_view=automatic or ?page=…, survives the GET form.
        $hidden = '';
        \parse_str((string) \wp_parse_url($base, PHP_URL_QUERY), $query);
        foreach ($query as $key => $value) {
            if (\is_string($value)) {
                $hidden .= Form::hidden((string) $key, $value);
            }
        }

        $options = '';
        foreach ($emails as $email) {
            $label = $this->email->automaticTemplate($email)['custom']
                ? \sprintf(
                    /* translators: %s: name of an automatic email, e.g. "Changed parts" */
                    \__('%s (changed)', 'orchestra-email'),
                    $email->label
                )
                : $email->label;
            $options .= '<option value="' . \esc_attr($email->id) . '"' . \selected($email->id, $selected->id, false)
                . '>' . \esc_html($label) . '</option>';
        }

        return '<form method="get" action="' . \esc_url($base) . '" class="orchestra-actions"'
            . ' data-orchestra-no-unsaved>' . $hidden
            . '<label for="orchestra-email-automatic-select">' . \esc_html__('Automatic email', 'orchestra-email')
            . '</label><select id="orchestra-email-automatic-select" name="' . self::SELECT_PARAMETER
            . '" data-orchestra-autosubmit style="width:auto">' . $options . '</select>'
            . Form::submit(\__('Show', 'orchestra-email')) . '</form>';
    }

    /**
     * The name shown as the sender of all emails, written on the Email page or automatic.
     */
    private static function senderName(): string
    {
        $custom = SenderName::custom();
        $html = '<div class="orchestra-card orchestra-stack"><h3 class="orchestra-card__title">'
            . \esc_html__('Sender name', 'orchestra-email') . ' '
            . ($custom !== ''
                ? Html::badge(\__('Changed', 'orchestra-email'), 'info')
                : Html::badge(\__('Default', 'orchestra-email')))
            . '</h3><p>' . \esc_html__(
                'Recipients see this name as the sender of all emails sent from here, written or automatic.'
                    . ' Replies still go to the reply address.',
                'orchestra-email'
            ) . '</p>'
            . Form::open(SenderNameController::ACTION, SenderNameController::ACTION, [], [
                'class' => 'orchestra-form orchestra-form--wide',
            ])
            . Html::field(
                'orchestra-email-sender-name',
                \__('Sender name', 'orchestra-email'),
                '<input type="text" id="orchestra-email-sender-name" name="' . SenderNameController::FIELD_NAME
                    . '" maxlength="' . SenderName::MAX_LENGTH . '" value="' . \esc_attr(SenderName::current())
                    . '" placeholder="' . \esc_attr(SenderName::default()) . '">'
            )
            . '<div class="orchestra-actions">' . Form::submit(\__('Save', 'orchestra-email'), 'primary', 'op', 'save');
        if ($custom !== '') {
            $html .= '<button type="submit" class="orchestra-button" name="op" value="reset" formnovalidate>'
                . \esc_html(\sprintf(
                    /* translators: %s: default sender name, e.g. "Orchestra" */
                    \__('Reset to "%s"', 'orchestra-email'),
                    SenderName::default()
                )) . '</button>';
        }

        return $html . '</div></form></div>';
    }

    private function card(AutomaticEmail $email): string
    {
        $template = $this->email->automaticTemplate($email);
        $prefix = 'orchestra-email-automatic';

        $placeholders = [];
        foreach ($email->placeholders as $name => $description) {
            $placeholders[] = '<li><code>{' . \esc_html($name) . '}</code> ' . \esc_html($description) . '</li>';
        }

        $html = '<div class="orchestra-card orchestra-stack"><h3 class="orchestra-card__title">'
            . \esc_html($email->label) . ' '
            . ($template['custom']
                ? Html::badge(\__('Changed', 'orchestra-email'), 'info')
                : Html::badge(\__('Default', 'orchestra-email')))
            . '</h3><p>' . \esc_html($email->description) . '</p>'
            . Form::open(
                AutomaticEmailsController::ACTION,
                AutomaticEmailsController::nonceAction($email->id),
                [AutomaticEmailsController::FIELD_ID => $email->id],
                ['class' => 'orchestra-form orchestra-form--wide']
            )
            . Html::field(
                $prefix . '-subject',
                \__('Subject', 'orchestra-email'),
                '<input type="text" id="' . $prefix . '-subject" name="subject" required maxlength="'
                    . EmailDraft::SUBJECT_MAX_LENGTH . '" value="' . \esc_attr($template['subject']) . '">'
            )
            . Html::field(
                // wp_editor() allows only lowercase letters and underscores.
                'orchestra_email_automatic',
                \__('Message', 'orchestra-email'),
                Editor::html('orchestra_email_automatic', 'body', $template['body'])
            );
        if ($placeholders !== []) {
            $html .= '<div class="orchestra-field__hint">' . \esc_html__(
                'These placeholders are replaced for every recipient:',
                'orchestra-email'
            ) . '<ul>' . \implode('', $placeholders) . '</ul></div>';
        }

        $html .= '<div class="orchestra-actions">'
            . Form::submit(\__('Save', 'orchestra-email'), 'primary', 'op', 'save');
        if ($template['custom']) {
            $html .= '<button type="submit" class="orchestra-button" name="op" value="reset" formnovalidate'
                . ' data-orchestra-confirm="' . \esc_attr__(
                    'Replace your text with the default text?',
                    'orchestra-email'
                ) . '">' . \esc_html__('Reset to default', 'orchestra-email') . '</button>';
        }

        return $html . '</div></form></div>';
    }
}
