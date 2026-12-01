<?php
namespace TorrentMonitor\Notify;

use TorrentMonitor\Data\Settings;
use TorrentMonitor\Messages;

// Sending notifications to the user according to the settings.
final class Notifications
{
    // Update of a topic. $topic - the topic: its notifier is told; without a topic (a download
    // from a watched user) the default one is.
    public static function update(string $tracker, string $message, string $date, string $topicUrl = '', ?array $topic = NULL): void
    {
        self::aboutTopic($topic, self::body($date, $tracker, $message, $topicUrl));
    }

    // Arbitrary message about a topic (it was added or replaced through Sonarr)
    public static function info(string $source, string $message, ?array $topic = NULL): void
    {
        self::aboutTopic($topic, self::body(date('Y-m-d H:i:s'), $source, $message, ''));
    }

    // Runtime error
    public static function warning(string $source, string $code, string $topicUrl = ''): void
    {
        self::system('notifyErrors', 'Предупреждение.', self::body(date('Y-m-d H:i:s'), $source, Messages::text($code), $topicUrl));
    }

    // A new version is out, or was installed
    public static function version(string $text): void
    {
        self::system('notifyVersions', 'Новая версия.', htmlspecialchars($text, ENT_QUOTES));
    }

    // TorrentMonitor works again after the server or the container was started
    public static function started(string $text): void
    {
        self::system('notifyStart', 'Запуск.', htmlspecialchars($text, ENT_QUOTES));
    }

    // Test message through the given service; TRUE if the service accepted it
    public static function test(string $service, string $address): bool
    {
        return self::check($service, $address)[0];
    }

    // Sends a test message and tells how it went: array(accepted, text). There is no other way to
    // find out whether an address and its keys work: the services have no call that only checks them.
    public static function check(string $service, string $address): array
    {
        $notifier = Services::get($service);
        if ($notifier === NULL)
            return array(FALSE, 'сервис не выбран');
        if (trim($address) === '')
            return array(FALSE, 'адрес или ключи не указаны');
        Services::$delivered = FALSE;
        Services::$reason = '';
        try
        {
            $notifier->send($address, 'Проверка.', self::body(date('Y-m-d H:i:s'), 'TorrentMonitor', 'Проверка уведомлений: всё работает.', ''));
        }
        catch (\Throwable $e)
        {
            return array(FALSE, 'сообщение не отправлено');
        }
        if (Services::$delivered)
            return array(TRUE, $service == 'E-mail' ? 'сообщение передано почтовой программе сервера' : 'сообщение отправлено');
        return array(FALSE, 'сервис не принял сообщение'.(Services::$reason !== '' ? ' — '.Services::$reason : ''));
    }

    private static function body(string $date, string $source, string $message, string $url): string
    {
        $body = '<i>Дата:</i>  '.htmlspecialchars($date, ENT_QUOTES)."\n"
            .'<i>Трекер:</i>  '.htmlspecialchars($source, ENT_QUOTES)."\n"
            .'<i>Сообщение:</i>  '.htmlspecialchars($message, ENT_QUOTES)."\n";
        if ($url !== '')
            $body .= 'Ссылка на тему: '.htmlspecialchars($url, ENT_QUOTES)."\n";
        return $body;
    }

    //to the notifier of a topic, or to the default one
    private static function aboutTopic(?array $topic, string $html): void
    {
        if ( ! Settings::on('send') || ! Settings::on('notifyTopics'))
            return;
        self::deliver($topic !== NULL ? Notifiers::forTopic($topic) : Notifiers::fallback(), 'Обновление.', $html);
    }

    //to the system notifier, if the setting $switch says that this is to be told about
    private static function system(string $switch, string $title, string $html): void
    {
        if ( ! Settings::on('send') || ! Settings::on($switch))
            return;
        self::deliver(Notifiers::system(), $title, $html);
    }

    private static function deliver(?array $notifier, string $title, string $html): void
    {
        $service = $notifier !== NULL ? Services::get($notifier['service']) : NULL;
        if ($service === NULL || $notifier['address'] === '')
            return;
        try
        {
            $service->send($notifier['address'], $title, $html);
        }
        catch (\Throwable $e)
        {
            // A notification must not stop the run
        }
    }
}
