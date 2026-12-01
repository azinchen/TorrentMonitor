<?php
namespace TorrentMonitor\Notify;

use TorrentMonitor\Data\Journal;
use TorrentMonitor\Data\Settings;
use TorrentMonitor\Data\Topics;
use TorrentMonitor\Storage\Files;

// Where notifications go (config.json, section "notifiers"). There may be any number of
// notifiers, of one service or of several: a notifier is a record
//   array('id' => 3, 'name' => 'Семья', 'service' => 'Telegram', 'address' => address or keys).
// Two of them have a role:
//   the default one gets the updates of the topics that name no notifier, and what was downloaded
//     from a watched user;
//   the system one gets what is not about a topic: errors, new versions, the start of TorrentMonitor.
// One notifier may have both roles. A topic remembers its notifier by the id (so a notifier can be
// renamed freely), or says that nobody is to be told about it (NONE).
final class Notifiers
{
    const SERVICES = array('E-mail', 'Prowl', 'Pushbullet', 'Pushover', 'Pushall', 'Telegram', 'Gotify');
    //the value of a topic's "notifier" field that means "do not notify"
    const NONE = 0;
    //how the API and the Sonarr webhook say the same
    const NONE_NAME = 'none';

    /** @return array[] every notifier, in the order they were added */
    public static function all(): array
    {
        return Files::config()->read()['notifiers'];
    }

    public static function get($id): ?array
    {
        foreach (self::all() as $notifier)
            if ($id !== NULL && $id !== '' && (int)$notifier['id'] === (int)$id)
                return $notifier;
        return NULL;
    }

    // a notifier by its name, whatever the case of the letters
    public static function byName(string $name): ?array
    {
        $name = mb_strtolower(trim($name));
        foreach (self::all() as $notifier)
            if ($name !== '' && mb_strtolower($notifier['name']) === $name)
                return $notifier;
        return NULL;
    }

    // a notifier as the API and the Sonarr webhook name it: by its number or by its name
    public static function resolve($which): ?array
    {
        $which = trim((string)$which);
        if ($which === '')
            return NULL;
        if (ctype_digit($which) && self::get((int)$which) !== NULL)
            return self::get((int)$which);
        return self::byName($which);
    }

    // The default notifier: the one marked so, otherwise the first one. NULL when there is none.
    public static function fallback(): ?array
    {
        $all = self::all();
        if (empty($all))
            return NULL;
        $marked = self::get(Files::config()->read()['defaultNotifier']);
        return $marked !== NULL ? $marked : $all[0];
    }

    // The system notifier: the one marked so, otherwise the default one. NULL when there is none.
    public static function system(): ?array
    {
        $marked = self::get(Files::config()->read()['systemNotifier']);
        return $marked !== NULL ? $marked : self::fallback();
    }

    // Who is told about a topic: its own notifier, or the default one when it names none (or names
    // one that is gone). NULL when the topic is not to be notified about, or there is nobody to tell.
    public static function forTopic(array $topic): ?array
    {
        if (self::silent($topic))
            return NULL;
        $own = isset($topic['notifier']) ? self::get($topic['notifier']) : NULL;
        return $own !== NULL ? $own : self::fallback();
    }

    //whether the topic says that nobody is to be told about it
    public static function silent(array $topic): bool
    {
        return isset($topic['notifier']) && (int)$topic['notifier'] === self::NONE;
    }

    // A name for a new notifier of this service that no notifier has yet: "Telegram", "Telegram 2", ...
    public static function suggestName(string $service): string
    {
        $base = in_array($service, self::SERVICES, TRUE) ? $service : 'Уведомления';
        for ($n = 1; ; $n++)
        {
            $name = $base.($n > 1 ? ' '.$n : '');
            if (self::byName($name) === NULL)
                return $name;
        }
    }

    // Adds a notifier (no id) or changes one. $fields: name, service, address. Returns the id, or
    // the reason it cannot be saved, as text.
    /** @return int|string */
    public static function save(array $fields, $id = NULL)
    {
        $before = $id !== NULL ? self::get($id) : NULL;
        if ($id !== NULL && $before === NULL)
            return 'Такого получателя уведомлений нет.';
        $record = $before !== NULL ? $before : array('name' => '', 'service' => '', 'address' => '');
        foreach (array('name', 'service', 'address') as $key)
            if (array_key_exists($key, $fields))
                $record[$key] = trim((string)$fields[$key]);
        if ( ! in_array($record['service'], self::SERVICES, TRUE))
            return 'Выберите сервис уведомлений.';
        if ($record['name'] === '')
            return 'У получателя уведомлений должно быть название.';
        if (mb_strtolower($record['name']) === self::NONE_NAME || ctype_digit($record['name']))
            return 'Такое название занято: выберите другое.';
        $same = self::byName($record['name']);
        if ($same !== NULL && ($before === NULL || (int)$same['id'] !== (int)$before['id']))
            return 'Получатель уведомлений с названием «'.$same['name'].'» уже есть.';
        if ($record['address'] === '')
            return 'Укажите адрес или ключи.';

        $saved = 0;
        Files::config()->update(function (&$data) use ($record, $before, &$saved) {
            if ($before === NULL)
            {
                $record = array('id' => (int)$data['nextNotifierId']++) + $record;
                $data['notifiers'][] = $record;
                //the first notifier has both roles
                if (count($data['notifiers']) == 1)
                    $data['defaultNotifier'] = $data['systemNotifier'] = $record['id'];
            }
            else
                foreach ($data['notifiers'] as $i => $notifier)
                    if ((int)$notifier['id'] === (int)$before['id'])
                        $data['notifiers'][$i] = $record;
            $saved = (int)$record['id'];
        });

        //an address carries keys: the journal says that it changed, not what it is
        if ($before === NULL)
            Journal::add('service', 'Получатель уведомлений «'.$record['name'].'» добавлен'.self::by().': '.$record['service']);
        else
        {
            $changes = array();
            foreach (array('name' => 'название', 'service' => 'сервис') as $key => $title)
                if ($before[$key] !== $record[$key])
                    $changes[] = $title.': '.$before[$key].' → '.$record[$key];
            if ($before['address'] !== $record['address'])
                $changes[] = 'адрес или ключи изменены';
            if ( ! empty($changes))
                Journal::add('service', 'Получатель уведомлений «'.$before['name'].'»'.self::by().': '.implode('; ', $changes));
        }
        return $saved;
    }

    // Gives a role to a notifier. $role: default | system.
    public static function setRole(string $role, $id): bool
    {
        $notifier = self::get($id);
        if ($notifier === NULL || ! in_array($role, array('default', 'system'), TRUE))
            return FALSE;
        $key = $role == 'default' ? 'defaultNotifier' : 'systemNotifier';
        //the role is where it is already, marked or not: nothing to write and nothing to say
        $holder = $role == 'default' ? self::fallback() : self::system();
        $changed = Files::config()->update(function (&$data) use ($notifier, $key, $holder) {
            if ($data[$key] !== NULL && (int)$data[$key] === (int)$notifier['id'])
                return FALSE;
            $data[$key] = (int)$notifier['id'];
            return TRUE;
        });
        if ($changed !== FALSE && ($holder === NULL || (int)$holder['id'] !== (int)$notifier['id']))
            Journal::add('service', ($role == 'default' ? 'Основной получатель уведомлений' : 'Получатель системных уведомлений').self::by().': «'.$notifier['name'].'»');
        return TRUE;
    }

    // Removes a notifier. The topics that named it follow the default one from now on.
    // Returns how many topics that is, or NULL if there is no such notifier.
    public static function delete($id): ?int
    {
        $notifier = self::get($id);
        if ($notifier === NULL)
            return NULL;
        $changes = array();
        foreach (Topics::all() as $topic)
            if ($topic['notifier'] !== NULL && (int)$topic['notifier'] === (int)$notifier['id'])
                $changes[$topic['id']] = array('notifier' => NULL);
        if ( ! empty($changes))
            Topics::updateMany($changes);
        Files::config()->update(function (&$data) use ($notifier) {
            $data['notifiers'] = array_values(array_filter($data['notifiers'], function ($n) use ($notifier) { return (int)$n['id'] !== (int)$notifier['id']; }));
            //a role that was marked on it goes back to "not marked": the first notifier, then the default one
            foreach (array('defaultNotifier', 'systemNotifier') as $key)
                if ($data[$key] !== NULL && (int)$data[$key] === (int)$notifier['id'])
                    $data[$key] = NULL;
        });
        Journal::add('service', 'Получатель уведомлений «'.$notifier['name'].'» удалён'.self::by()
            .( ! empty($changes) ? '; тем, которые перешли к основному: '.count($changes) : ''));
        return count($changes);
    }

    //whether notifications are sent at all
    public static function enabled(): bool
    {
        return Settings::on('send') && ! empty(self::all());
    }

    //who makes the change, as the journal names it
    private static function by(): string
    {
        return Journal::$by !== '' ? ' ('.Journal::$by.')' : '';
    }
}
