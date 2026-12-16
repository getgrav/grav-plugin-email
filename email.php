<?php
namespace Grav\Plugin;

use Composer\Autoload\ClassLoader;
use Grav\Common\Data\Data;
use Grav\Common\Data\ValidationException;
use Grav\Common\Grav;
use Grav\Common\Plugin;
use Grav\Common\Utils;
use Grav\Plugin\Email\Email;
use RocketTheme\Toolbox\Event\Event;
use Symfony\Component\Mailer\Exception\TransportException;

class EmailPlugin extends Plugin
{
    /**
     * @var Email
     */
    protected $email;

    /**
     * The files each submitted form uploaded, by form and field.
     *
     * @var array<int, array<string, string[]>>
     */
    protected $formUploads = [];

    /**
     * @return array
     */
    public static function getSubscribedEvents()
    {
        return [
            'onPluginsInitialized'      => ['onPluginsInitialized', 0],
            'onFormValidationProcessed' => ['onFormValidationProcessed', 0],
            'onFormProcessed'           => ['onFormProcessed', 0],
            'onTwigTemplatePaths'       => ['onTwigTemplatePaths', 0],
            'onSchedulerInitialized'    => ['onSchedulerInitialized', 0],
            'onAdminSave'               => ['onAdminSave', 0],
            'onApiRegisterRoutes'       => ['onApiRegisterRoutes', 0],
        ];
    }

    /**
     * Register API routes for sending emails via the Grav API plugin.
     */
    public function onApiRegisterRoutes(Event $event): void
    {
        $routes = $event['routes'];
        $routes->post('/email/send', [\Grav\Plugin\Email\EmailApiController::class, 'send']);
        $routes->post('/email/test', [\Grav\Plugin\Email\EmailApiController::class, 'test']);
    }

    /**
     * @return ClassLoader
     */
    public function autoload(): ClassLoader
    {
        return require __DIR__ . '/vendor/autoload.php';
    }

    /**
     * Initialize emailing.
     */
    public function onPluginsInitialized()
    {
        $this->email = new Email();

        if ($this->email::enabled()) {
            $this->grav['Email'] = $this->email;
        }
    }

    /**
     * Add twig paths to plugin templates.
     */
    public function onTwigTemplatePaths()
    {
        $twig = $this->grav['twig'];
        $twig->twig_paths[] = __DIR__ . '/templates';
    }

    /**
     * Force compile during save if admin plugin save
     *
     * @param Event $event
     */
    public function onAdminSave(Event $event)
    {
        /** @var Data $obj */
        $obj = $event['object'];

        if ($obj instanceof Data && $obj->blueprints()->getFilename() === 'email/blueprints') {
            $current_pw = $this->grav['config']->get('plugins.email.mailer.smtp.password');
            $new_pw = $obj->get('mailer.smtp.password');
            if (!empty($current_pw) && empty($new_pw)) {
                $obj->set('mailer.smtp.password', $current_pw);
            }

        }
    }

    /**
     * Note the files the submission uploaded before any form action moves them.
     *
     * @param Event $event
     */
    public function onFormValidationProcessed(Event $event)
    {
        $this->rememberUploads($event['form']);
    }

    /**
     * Send email when processing the form data.
     *
     * @param Event $event
     */
    public function onFormProcessed(Event $event)
    {
        $form = $event['form'];
        $action = $event['action'];
        $params = $event['params'];

        if (!$this->email->enabled()) {
            return;
        }

        switch ($action) {
            case 'email':
                // Prepare Twig variables
                $vars = array(
                    'form' => $form,
                    'page' => $this->grav['page']
                );

                // Copy files now, we need those.
                // TODO: needs an update
                $this->rememberUploads($form);
                $form->legacyUploads();
                $form->copyFiles();

                $this->grav->fireEvent('onEmailSend', new Event(['params' => &$params, 'vars' => &$vars]));

                if (Utils::isAssoc($params)) {
                    $this->sendFormEmail($form, $params, $vars, $event);
                } else {
                    foreach ($params as $email) {
                        $this->sendFormEmail($form, $email, $vars, $event);
                    }
                }

                break;
        }
    }

    protected function sendFormEmail($form, $params, $vars, $event)
    {
        // Build message
        // Form `email` actions are page-authored and use Twig in their addresses.
        $message = $this->email->buildMessage($params, $vars, true);
        $locator = $this->grav['locator'];

        if (isset($params['attachments'])) {
            $filesToAttach = (array)$params['attachments'];
            if ($filesToAttach) foreach ($filesToAttach as $fileToAttach) {
                $filesValues = $form->value($fileToAttach);
                $uploaded = $this->uploadedPaths($form, (string)$fileToAttach);

                if ($filesValues) foreach($filesValues as $fileValues) {
                    if (isset($fileValues['file'])) {
                        $filename = $fileValues['file'];
                    } else {
                        $filename = $fileValues['path'];
                    }

                    // A NUL byte in the path makes Symfony Mime's is_file()/fopen() throw
                    // a ValueError at send time (PHP 8.6 for is_file), which no catch
                    // here would stop. Skip and log it like any other unusable attachment.
                    if (is_string($filename) && strpos($filename, "\0") !== false) {
                        $this->grav['log']->error('plugin-email: skipped a form attachment whose path contains a NUL byte');
                        continue;
                    }

                    $filename = $locator->findResource($filename, true, true);

                    // Only attach a file this submission uploaded to the field. The value
                    // can also come from the posted data or the page's form defaults.
                    $real = is_string($filename) && $filename !== '' ? realpath($filename) : false;
                    if ($real === false || !in_array($real, $uploaded, true)) {
                        $this->grav['log']->warning(sprintf('plugin-email: skipped a form attachment for "%s" that was not uploaded with this submission', $fileToAttach));
                        continue;
                    }

                    try {
                        $message->attachFromPath($filename);
                    } catch (\Exception $e) {
                        // Log any issues
                        $this->grav['log']->error($e->getMessage());
                    }
                }
            }
        }

        //fire event to apply optional signers
        $this->grav->fireEvent('onEmailMessage', new Event(['message' => $message, 'params' => $params, 'form' => $form]));

        // Send e-mail

         $status = $this->email->send($message);

         if ($status < 1) {
            $this->grav->fireEvent('onFormValidationError', new Event([
                'form' => $form,
                'message' => $this->sendFailureMessage($params),
            ]));
            $event->stopPropagation();
            return;
        }

        //fire event after eMail was sent
        $this->grav->fireEvent('onEmailSent', new Event(['message' => $message, 'params' => $params, 'form' => $form]));
    }

    /**
     * Remember the files a form's flash holds for this submission, once per form.
     *
     * @param object $form
     * @return void
     */
    protected function rememberUploads($form)
    {
        if (!is_object($form) || isset($this->formUploads[spl_object_id($form)])) {
            return;
        }

        $uploads = [];
        if (method_exists($form, 'getFlash')) {
            try {
                foreach ($form->getFlash()->getFilesByFields() as $field => $files) {
                    foreach ((array)$files as $file) {
                        $destination = is_object($file) && method_exists($file, 'getDestination') ? (string)$file->getDestination() : '';
                        if ($destination !== '') {
                            $uploads[(string)$field][] = $destination;
                        }
                    }
                }
            } catch (\Throwable $e) {
                $uploads = [];
            }
        }

        $this->formUploads[spl_object_id($form)] = $uploads;
    }

    /**
     * Where the files this submission uploaded to a field are now.
     *
     * @param object $form
     * @param string $field
     * @return string[]
     */
    protected function uploadedPaths($form, string $field): array
    {
        $this->rememberUploads($form);

        $locator = $this->grav['locator'];
        $paths = [];
        foreach ($this->formUploads[spl_object_id($form)][$field] ?? [] as $destination) {
            if (strpos($destination, "\0") !== false) {
                continue;
            }
            $resolved = $locator->findResource($destination, true, true);
            $real = is_string($resolved) && $resolved !== '' ? realpath($resolved) : false;
            if ($real !== false) {
                $paths[] = $real;
            }
        }

        return $paths;
    }

    /**
     * What to tell the visitor when a form's email could not be sent.
     *
     * The transport's own words used to go straight onto the page. They are
     * written for whoever configured the mail account, not for whoever filled in
     * the contact form, and they routinely name the mail server, the login being
     * used and exactly why it was refused — which is ugly and is more than an
     * anonymous visitor has any business reading. The detail goes to the Grav
     * log instead, where the site owner will actually look for it.
     *
     * What the visitor gets, in order: an `error_message` on the email action,
     * then the plugin's own `error_message` setting, then a translated default.
     * With Grav's debugger switched on the transport's text is appended anyway,
     * because at that point the person reading the form is the person
     * configuring it.
     *
     * @param  array  $params  the email action's parameters
     * @return string
     */
    protected function sendFailureMessage(array $params): string
    {
        $detail = trim((string) $this->email->getLastSendMessage());

        // The site owner's copy, with everything in it.
        $this->grav['log']->error('plugin-email: could not send the form email: ' . ($detail !== '' ? $detail : 'no reason reported by the transport'));

        $message = $params['error_message'] ?? $this->grav['config']->get('plugins.email.error_message');

        if (!is_string($message) || trim($message) === '') {
            $message = 'PLUGIN_EMAIL.FORM_SEND_FAILURE';
        }

        // Run it through the translator either way, so a site may configure a
        // literal sentence or a language key of its own and both work.
        $message = $this->grav['language']->translate($message);

        if ($detail !== '' && $this->grav['config']->get('system.debugger.enabled')) {
            $message .= ' (' . $detail . ')';
        }

        return $message;
    }

    /**
     * Used for dynamic blueprint field
     *
     * @return array
     */
    public static function getEngines(): array
    {
        $engines = (object) [
            'sendmail' => 'Sendmail',
            'smtp' => 'SMTP',
            'smtps' => 'SMTPS',
            'native' => 'Native',
            'none' => 'PLUGIN_ADMIN.DISABLED',
        ];
        Grav::instance()->fireEvent('onEmailEngines', new Event(['engines' => $engines]));
        return (array) $engines;
    }

    /**
     * The choices for newsletter mail: the site's own engine first, then every
     * engine except Disabled, because newsletters that cannot be sent are
     * switched off in the newsletter add-on, not here.
     */
    public static function getMarketingEngines(): array
    {
        $engines = static::getEngines();
        unset($engines['none']);

        return ['' => 'PLUGIN_EMAIL.MARKETING_ENGINE_SAME'] + $engines;
    }

    /**
     * @deprecated 4.0 Switched from Swiftmailer to Symfony/Mailer - No longer supported
     */
    public function onSchedulerInitialized(Event $e)
    {

    }

}
