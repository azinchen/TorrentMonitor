<?php
namespace TorrentMonitor\Web;

use TorrentMonitor\App;
use TorrentMonitor\Client\Clients;
use TorrentMonitor\Data\Accounts;
use TorrentMonitor\Data\Journal;
use TorrentMonitor\Data\Pending;
use TorrentMonitor\Data\Settings;
use TorrentMonitor\Data\State;
use TorrentMonitor\Data\Topics;
use TorrentMonitor\Data\Users;
use TorrentMonitor\Data\Warnings;
use TorrentMonitor\Engine\About;
use TorrentMonitor\Engine\Delivery;
use TorrentMonitor\Engine\Launcher;
use TorrentMonitor\Engine\Lock;
use TorrentMonitor\Engine\Runner;
use TorrentMonitor\Messages;
use TorrentMonitor\Notify\Notifications;
use TorrentMonitor\Notify\Notifiers;
use TorrentMonitor\Storage\Files;
use TorrentMonitor\Storage\StorageException;
use TorrentMonitor\Time;
use TorrentMonitor\Tracker\Registry;
use TorrentMonitor\Tracker\TrackerException;
use TorrentMonitor\Update\Release;
use TorrentMonitor\Update\Updater;

//Web interface requests: POST /ui/<action> with a JSON body, JSON response.
//Response: {ok: true, ...data} or {ok: false, message: "..."}.
final class Ui
{
    //actions available without logging in
    const OPEN = array('boot', 'login', 'setup');

    //settings changed on the «Настройки» (Settings) page (passwords and the API key have separate actions)
    const SETTINGS = array('serverAddress', 'auth', 'rss', 'debug', 'autoUpdate', 'userAgent', 'httpTimeout', 'flaresolverrUrl',
        'proxy', 'proxyAddress', 'proxyType', 'useTorrent',
        'deleteDistribution', 'deleteOldFiles', 'deleteFilesOnRemove', 'stopAfterDays', 'removeOnSeriesDelete', 'sonarrReplaceTopic', 'sonarrReplaceTorrent',
        'send', 'notifyTopics', 'notifyErrors', 'notifyVersions', 'notifyStart', 'trackerTimezone', 'updateChannel', 'dataFileMode', 'httpConcurrency', 'httpSites', 'journalSize', 'debugKeep');

    private array $in = array();

    public static function handle(string $action): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        $ui = new self();
        try
        {
            if ($_SERVER['REQUEST_METHOD'] != 'POST')
                $ui->fail('Нужен запрос POST.', 405);
            // A damaged data file is brought back from its copy. The password is in the very file
            // that may be damaged, so nobody can be asked for it: the action is open, but does
            // something only while a file is damaged, and only puts back the program's own copy.
            // Without damage the same action goes the usual way, behind the password (see doDataRestore).
            $damaged = $action == 'data.restore' ? Files::restorable() : NULL;
            if ($damaged !== NULL)
            {
                $body = json_decode((string)file_get_contents('php://input'), TRUE);
                $copy = is_array($body) && isset($body['copy']) && is_string($body['copy']) ? $body['copy'] : '';
                if ( ! Files::restore($damaged['file'], $copy))
                    $ui->fail('Вернуть файл из этой копии не удалось.', 409);
                echo json_encode(array('ok' => TRUE, 'message' => 'Файл возвращён из копии.'), JSON_UNESCAPED_UNICODE);
                return;
            }
            $problem = App::storageProblem();
            if ($problem !== NULL)
                $ui->fail($problem, 503, array('restore' => Files::restorable()));
            Auth::start();
            Journal::$by = 'интерфейс';
            if ( ! Auth::csrfValid() && $action != 'boot')
                $ui->fail('Страница устарела. Обновите её.', 403);
            if ( ! in_array($action, self::OPEN, TRUE) && ! Auth::ok())
                $ui->fail('Нужно войти.', 401);

            $body = json_decode((string)file_get_contents('php://input'), TRUE);
            $ui->in = is_array($body) ? $body : array();
            $method = 'do'.str_replace(' ', '', ucwords(str_replace(array('.', '-'), ' ', $action)));
            if ( ! preg_match('/^[a-z.\-]+$/', $action) || ! method_exists($ui, $method))
                $ui->fail('Неизвестное действие.', 404);
            $result = $ui->$method();
            echo json_encode(array('ok' => TRUE) + (is_array($result) ? $result : array()), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        catch (StorageException $e)
        {
            $ui->fail($e->getMessage(), 503, array('restore' => Files::restorable()));
        }
        catch (\Throwable $e)
        {
            $ui->fail(App::unexpected($e, 'интерфейс, '.$action), 500);
        }
    }

    /** @return never */
    private function fail(string $message, int $code = 200, array $more = array())
    {
        http_response_code($code);
        echo json_encode(array('ok' => FALSE, 'message' => $message) + $more, JSON_UNESCAPED_UNICODE);
        exit;
    }

    private function str(string $key, string $default = ''): string
    {
        return isset($this->in[$key]) && is_scalar($this->in[$key]) ? trim((string)$this->in[$key]) : $default;
    }

    private function flag(string $key): bool
    {
        return ! empty($this->in[$key]) && $this->in[$key] !== 'false' && $this->in[$key] !== '0';
    }

    //whether initial setup is needed: there is no data yet
    private static function fresh(): bool
    {
        return ! is_file(Files::dir().'/config.json');
    }

    // ----------------------------------------------------------- login, startup

    private function doBoot(): array
    {
        $result = array('csrf' => Auth::csrf(), 'version' => App::version(), 'setup' => self::fresh(), 'in' => FALSE);
        if ($result['setup'])
            $result['suggestedAddress'] = self::guessAddress();
        elseif (Auth::ok())
            $result = array('in' => TRUE) + $result + $this->doOverview();
        return $result;
    }

    private static function guessAddress(): string
    {
        $https = ( ! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] != 'off') || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] == 'https');
        return ($https ? 'https' : 'http').'://'.(isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost').'/';
    }

    private function doLogin(): array
    {
        usleep(300000); //slows down password guessing
        if (self::fresh())
            $this->fail('Сначала выполните первоначальную настройку.');
        if ( ! Auth::login((string)(isset($this->in['password']) ? $this->in['password'] : ''), $this->flag('remember')))
        {
            Journal::failedSignIn(isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : '');
            $this->fail('Неверный пароль.');
        }
        return array('in' => TRUE) + $this->doOverview();
    }

    private function doLogout(): array
    {
        Auth::logout();
        return array();
    }

    //Initial setup: password, address, torrent client.
    private function doSetup(): array
    {
        if ( ! self::fresh())
            $this->fail('TorrentMonitor уже настроен.');
        $password = (string)(isset($this->in['password']) ? $this->in['password'] : '');
        $protect = ! $this->flag('noPassword');
        if ($protect && strlen($password) < 4)
            $this->fail('Пароль должен быть не короче 4 символов.');

        $values = array('auth' => $protect ? '1' : '0', 'ApiKey' => bin2hex(random_bytes(32)),
            'serverAddress' => rtrim($this->str('serverAddress', self::guessAddress()), '/').'/');
        //the torrent client, if one is named: the first of the list and so the default one
        $client = NULL;
        if ($this->str('torrentClient') !== '' && isset(Clients::CLASSES[$this->str('torrentClient')]) && $this->str('torrentAddress') !== '')
        {
            $values['useTorrent'] = '1';
            $client = array('name' => Clients::suggestName($this->str('torrentClient')), 'type' => $this->str('torrentClient'), 'address' => $this->str('torrentAddress'),
                'login' => $this->str('torrentLogin'), 'password' => (string)(isset($this->in['torrentPassword']) ? $this->in['torrentPassword'] : ''),
                'path' => $this->str('pathToDownload'));
        }
        Settings::setMany($values);
        if ($client !== NULL)
            Clients::save($client);
        if ($protect)
        {
            Auth::setPassword($password);
            Auth::login($password, FALSE);
        }
        return array('in' => TRUE) + $this->doOverview();
    }

    // ------------------------------------------------------------------- data

    //Everything the interface shows. Requested after login and after every change.
    private function doOverview(): array
    {
        $settings = Settings::all();
        $stopAfter = (int)$settings['stopAfterDays'];
        $warnings = array();
        foreach (Warnings::all() as $w)
            $warnings[] = array('id' => $w['id'], 'time' => $w['time'], 'timeUtc' => Time::serverUtc((string)$w['time']), 'source' => $w['source'], 'code' => $w['code'],
                'text' => Messages::text($w['code']), 'topic' => $w['topicId']);

        $topics = array();
        //how many topics each torrent client gets: id => number
        $used = array();
        //how many topics name each client as their own (the rest follow the default one)
        $named = array();
        //how many topics name each notifier as their own
        $told = array();
        $pending = Pending::all();
        foreach (Topics::all() as $t)
        {
            $known = Registry::has($t['tracker']);
            $zone = Time::zone($t['tracker']);
            $topics[] = array(
                //the release date is the tracker's clock, the rest is the server's: the page shows both in the browser's time zone
                'updatedAtUtc' => Time::utc((string)$t['updatedAt'], $zone), 'zone' => Time::label($zone, (string)$t['updatedAt']),
                'addedAtUtc' => Time::serverUtc((string)$t['addedAt']),
                'id' => $t['id'], 'tracker' => $t['tracker'], 'kind' => $known ? Registry::kind($t['tracker']) : 'topic', 'name' => $t['name'],
                'topicId' => $t['topicId'], 'url' => $known && $t['topicId'] !== '' ? Registry::get($t['tracker'])->topicUrl($t['topicId']) : '',
                'quality' => $t['quality'], 'episode' => $t['episode'], 'updatedAt' => $t['updatedAt'], 'autoRename' => (bool)$t['autoRename'],
                'path' => $t['path'], 'category' => $t['category'], 'script' => $t['script'], 'paused' => (bool)$t['paused'],
                'error' => (bool)$t['error'], 'inClient' => $t['hash'] !== '', 'stopAfterDays' => $t['stopAfterDays'],
                'stopped' => Topics::expired($t, $stopAfter), 'waiting' => isset($pending[(string)$t['id']]),
                'addedAt' => $t['addedAt'], 'lastActivityAt' => $t['lastActivityAt'], 'supported' => $known,
                'sonarrTitle' => $t['sonarrTitle'], 'sonarrSeasons' => array_values((array)$t['sonarrSeasons']),
                //client - the topic's own torrent client (NULL - the default one); clientId, clientName - the one it is passed to
                'client' => $t['client'] !== NULL && Clients::get($t['client']) !== NULL ? (int)$t['client'] : NULL,
                'clientId' => ($client = Clients::forTopic($t)) !== NULL ? (int)$client['id'] : NULL, 'clientName' => $client !== NULL ? $client['name'] : '',
                //notifier - the topic's own notifier (NULL - the default one, 0 - nobody is told); notifierName - who is told
                'notifier' => Notifiers::silent($t) ? Notifiers::NONE : ($t['notifier'] !== NULL && Notifiers::get($t['notifier']) !== NULL ? (int)$t['notifier'] : NULL),
                'notifierName' => ($notifier = Notifiers::forTopic($t)) !== NULL ? $notifier['name'] : '',
            );
            if ($t['notifier'] !== NULL && ! Notifiers::silent($t))
                $told[(int)$t['notifier']] = (isset($told[(int)$t['notifier']]) ? $told[(int)$t['notifier']] : 0) + 1;
            if ($client !== NULL)
                $used[$client['id']] = (isset($used[$client['id']]) ? $used[$client['id']] : 0) + 1;
            if ($t['client'] !== NULL)
                $named[(int)$t['client']] = (isset($named[(int)$t['client']]) ? $named[(int)$t['client']] : 0) + 1;
        }

        //the torrent clients, without their passwords
        $default = Clients::fallback();
        $clientList = array();
        foreach (Clients::all() as $c)
            $clientList[] = array('id' => (int)$c['id'], 'name' => $c['name'], 'type' => $c['type'], 'address' => $c['address'], 'login' => $c['login'],
                'hasPassword' => $c['password'] !== '', 'path' => $c['path'], 'category' => $c['category'],
                'default' => $default !== NULL && (int)$default['id'] === (int)$c['id'],
                //how many topics are passed to it, with torrents passing switched on
                'topics' => isset($used[$c['id']]) ? $used[$c['id']] : 0, 'own' => isset($named[(int)$c['id']]) ? $named[(int)$c['id']] : 0,
                //whether the client can tell what it is doing with its torrents
                'statuses' => ! in_array($c['type'], array('SynologyDS', 'TorrServer'), TRUE));

        //who gets notifications, and in which role
        $defaultNotifier = Notifiers::fallback();
        $systemNotifier = Notifiers::system();
        $notifierList = array();
        foreach (Notifiers::all() as $n)
            $notifierList[] = array('id' => (int)$n['id'], 'name' => $n['name'], 'service' => $n['service'], 'address' => $n['address'],
                'default' => (int)$defaultNotifier['id'] === (int)$n['id'], 'system' => (int)$systemNotifier['id'] === (int)$n['id'],
                'own' => isset($told[(int)$n['id']]) ? $told[(int)$n['id']] : 0);

        $users = array();
        foreach (Users::all() as $u)
        {
            $found = Users::found(function ($f) use ($u) { return $f['userId'] == $u['id'] && $f['unread']; });
            usort($found, function ($a, $b) { return strcmp($b['date'], $a['date']) ?: (int)$b['topicId'] - (int)$a['topicId']; });
            $items = array();
            foreach ($found as $f)
                $items[] = array('id' => $f['id'], 'section' => $f['section'], 'title' => $f['title'], 'date' => $f['date'],
                    'url' => Registry::has($f['tracker']) ? Registry::get($f['tracker'])->topicUrl($f['topicId']) : '');
            $users[] = array('id' => $u['id'], 'tracker' => $u['tracker'], 'name' => $u['name'], 'found' => $items);
        }

        $trackers = array();
        $proxies = Accounts::proxies();
        $counts = Warnings::counts();
        foreach (Registry::names() as $name)
        {
            $account = Accounts::get($name);
            $proxy = isset($proxies[$name]) ? $proxies[$name] : array();
            $trackers[] = array(
                'name' => $name, 'kind' => Registry::kind($name), 'needsAccount' => Registry::needsAccount($name), 'accountOptional' => Registry::accountOptional($name), 'watchesUsers' => Registry::watchesUsers($name),
                'ready' => Registry::ready($name), 'login' => $account['login'], 'hasPassword' => $account['password'] !== '', 'passkey' => $account['passkey'],
                'usesPasskey' => FALSE, 'address' => $account['address'], 'timezone' => Accounts::timezone($name), 'defaultAddress' => Registry::get($name)->base(),
                'hasCookie' => Accounts::cookie($name) !== '',
                'proxy' => isset($proxy['use']) ? ($proxy['use'] == 'yes' ? 'own' : 'off') : 'default',
                'proxyAddress' => isset($proxy['address']) ? (string)$proxy['address'] : '', 'proxyType' => isset($proxy['type']) ? strtoupper((string)$proxy['type']) : 'SOCKS5',
                'warnings' => isset($counts[$name]) ? $counts[$name] : 0,
            );
        }

        $shown = array_intersect_key($settings, array_flip(self::SETTINGS));
        $shown['hasApiKey'] = $settings['ApiKey'] !== '';

        $release = Release::latest();

        return array(
            'topics' => $topics, 'users' => $users, 'trackers' => $trackers, 'settings' => $shown, 'warnings' => $warnings,
            'categories' => Topics::categories(), 'sonarrTitles' => Topics::sonarrTitles(), 'clientTypes' => array_keys(Clients::CLASSES), 'clients' => $clientList,
            'notifiers' => $notifierList, 'services' => Notifiers::SERVICES,
            'timezones' => Time::names(),
            'status' => array(
                'version' => App::versionLabel(), 'lastRun' => State::lastRun(), 'lastRunUtc' => Time::serverUtc((string)State::lastRun()), 'lastRunSummary' => State::lastRunSummary(), 'running' => Lock::busy(), 'client' => Clients::enabled() ? Clients::fallback()['name'] : NULL,
                'authRequired' => Auth::required(), 'wiki' => Release::wikiUrl(),
                'update' => Release::isNewer($release) ? array('version' => $release['version'], 'notes' => $release['notes'], 'url' => $release['url'], 'downgrade' => Release::isDowngrade($release)) : NULL,
            ),
        );
    }

    // ------------------------------------------------------------------ topics

    //topic fields shared by adding and editing
    private function topicFields(): array
    {
        $fields = array('path' => $this->str('path'), 'category' => $this->str('category'), 'script' => $this->str('script'));
        if ($fields['path'] !== '' && substr($fields['path'], -1) != '/' && substr($fields['path'], -1) != '\\')
            $fields['path'] .= '/';
        $days = isset($this->in['stopAfterDays']) ? $this->in['stopAfterDays'] : NULL;
        $fields['stopAfterDays'] = ($days === NULL || $days === '') ? NULL : max(0, (int)$days);
        //the torrent client: sent by the form of a topic; empty - the default one
        if (array_key_exists('client', $this->in))
        {
            $client = $this->in['client'];
            if ($client === NULL || $client === '')
                $fields['client'] = NULL;
            elseif (Clients::get($client) === NULL)
                $this->fail('Такого torrent-клиента нет.');
            else
                $fields['client'] = (int)$client;
        }
        //who is told about the updates: sent by the form of a topic; empty - the default notifier, "none" - nobody
        if (array_key_exists('notifier', $this->in))
        {
            $notifier = $this->in['notifier'];
            if ($notifier === NULL || $notifier === '')
                $fields['notifier'] = NULL;
            elseif ($notifier === Notifiers::NONE_NAME)
                $fields['notifier'] = Notifiers::NONE;
            elseif (Notifiers::get($notifier) === NULL)
                $this->fail('Такого получателя уведомлений нет.');
            else
                $fields['notifier'] = (int)$notifier;
        }
        return $fields;
    }

    //link of a forum topic to a series in Sonarr, from the form
    private function sonarrLink(?array $topic): array
    {
        $link = Topics::sonarrLink($this->str('sonarrTitle'), isset($this->in['sonarrSeasons']) ? $this->in['sonarrSeasons'] : '', $topic);
        if (is_string($link))
            $this->fail($link);
        return $link;
    }

    private function quality(): string
    {
        $quality = $this->str('quality', 'sd');
        return in_array($quality, array('sd', '720', '1080'), TRUE) ? $quality : 'sd';
    }

    private function doTopicAdd(): array
    {
        $fields = $this->topicFields();
        if ($this->str('kind') == 'series')
        {
            $tracker = $this->str('tracker');
            $name = $this->str('name');
            if (Registry::kind($tracker) != 'series')
                $this->fail('Выберите трекер.');
            if ( ! Registry::ready($tracker))
                $this->fail('Сначала укажите учётные данные для '.$tracker.' на странице «Трекеры».');
            if ($name === '' || ! Registry::get($tracker)->validName($name))
                $this->fail('Недопустимое название сериала. Укажите его так, как оно написано на трекере (латиницей).');
            if (Topics::findSeries($tracker, $name, $this->quality()) !== NULL)
                $this->fail('Этот сериал в таком качестве уже отслеживается.');
            Topics::add($fields + array('tracker' => $tracker, 'name' => $name, 'quality' => $this->quality()));
            return array('message' => 'Сериал добавлен.') + $this->doOverview();
        }

        $parsed = Registry::fromUrl($this->str('url'));
        if ($parsed === NULL)
            $this->fail('Не удалось распознать ссылку. Нужна ссылка на тему одного из поддерживаемых трекеров.');
        if ( ! Registry::ready($parsed['tracker']))
            $this->fail('Сначала укажите учётные данные для '.$parsed['tracker'].' на странице «Трекеры».');
        if (Topics::find($parsed['tracker'], $parsed['topicId']) !== NULL)
            $this->fail('Эта тема уже отслеживается.');
        $fields += $this->sonarrLink(NULL);
        $name = $this->str('name');
        Topics::add($fields + $parsed + array('name' => $name !== '' ? $name : self::title($parsed), 'autoRename' => $name === '' || $this->flag('autoRename')));
        return array('message' => 'Тема добавлена.') + $this->doOverview();
    }

    //topic title from the tracker; on failure - the link (the title will be filled in on the first check)
    private static function title(array $parsed): string
    {
        try
        {
            $tracker = Registry::get($parsed['tracker']);
            $tracker->login();
            $title = $tracker->title($parsed['topicId']);
            if ( ! empty($title))
                return $title;
        }
        catch (\Throwable $e)
        {
        }
        return '';
    }

    private function doTopicSave(): array
    {
        $topic = Topics::get(isset($this->in['id']) ? $this->in['id'] : 0);
        if ($topic === NULL)
            $this->fail('Тема не найдена.');
        $fields = $this->topicFields() + array('name' => $this->str('name'), 'paused' => $this->flag('paused'));
        if (Registry::kind($topic['tracker']) == 'series')
        {
            if ($fields['name'] === '' || ! Registry::get($topic['tracker'])->validName($fields['name']))
                $this->fail('Недопустимое название сериала.');
            $fields['quality'] = $this->quality();
        }
        else
        {
            $fields['autoRename'] = $this->flag('autoRename');
            //the link to Sonarr changes only when the form sends it (other callers leave it as it is)
            if (array_key_exists('sonarrTitle', $this->in) || array_key_exists('sonarrSeasons', $this->in))
                $fields = $this->sonarrLink($topic) + $fields;
            if ($this->str('url') !== '')
            {
                $parsed = Registry::fromUrl($this->str('url'));
                if ($parsed === NULL)
                    $this->fail('Не удалось распознать ссылку на тему.');
                $other = Topics::find($parsed['tracker'], $parsed['topicId']);
                if ($other !== NULL && $other['id'] != $topic['id'])
                    $this->fail('Тема с этой ссылкой уже отслеживается.');
                $fields += $parsed;
            }
        }
        //"download again": on the next check the torrent will be treated as new
        if ($this->flag('reset'))
            $fields = array('updatedAt' => '', 'episode' => '', 'error' => FALSE) + $fields;

        // The topic goes to another torrent client. Its torrent is taken out of the former client
        // only if the form says so (like on deleting a topic), and is passed to the new one from the
        // torrent file TorrentMonitor has saved; without that file the topic waits for its next update.
        $from = Clients::forTopic($topic);
        $to = array_key_exists('client', $fields) ? Clients::forTopic(array('client' => $fields['client'])) : $from;
        $moved = $from !== NULL && $to !== NULL && (int)$from['id'] !== (int)$to['id'];
        $note = '';
        if ($moved && $topic['hash'] !== '')
        {
            $removed = $this->flag('moveRemove') && Delivery::removeFromClient($topic['hash'], $this->flag('moveDeleteData'), $topic);
            $fields['hash'] = '';
            $note = $removed ? ' Раздача удалена из «'.$from['name'].'».' : '';
        }
        Topics::update($topic['id'], $fields);
        if ($moved)
        {
            $now = Topics::get($topic['id']);
            $file = Delivery::fileName($now['tracker'], $now['topicId'] !== '' ? $now['topicId'] : $now['name']);
            $hash = $topic['hash'] !== '' && is_file(App::torrentsDir().'/'.$file) ? Delivery::toClient($now, $now['name'], $file, (string)$now['updatedAt']) : NULL;
            if ($hash !== NULL)
            {
                Topics::update($topic['id'], array('hash' => $hash));
                $note .= ' Раздача передана в «'.$to['name'].'».';
            }
            elseif ($topic['hash'] !== '')
                $note .= ' В «'.$to['name'].'» раздача попадёт со следующим обновлением темы.';
            Journal::add('topic', 'Тема «'.($now['name'] !== '' ? $now['name'] : $now['topicId']).'» перенесена (интерфейс): «'.$from['name'].'» → «'.$to['name'].'».'.$note);
        }
        return array('message' => 'Сохранено.'.$note) + $this->doOverview();
    }

    private function doTopicPause(): array
    {
        if ( ! Topics::update(isset($this->in['id']) ? $this->in['id'] : 0, array('paused' => $this->flag('paused'))))
            $this->fail('Тема не найдена.');
        return $this->doOverview();
    }

    private function doTopicDelete(): array
    {
        $topic = Topics::get(isset($this->in['id']) ? $this->in['id'] : 0);
        if ($topic === NULL)
            $this->fail('Тема не найдена.');
        $removed = $this->flag('removeFromClient') && $topic['hash'] !== ''
            && Delivery::removeFromClient($topic['hash'], isset($this->in['deleteData']) ? $this->flag('deleteData') : NULL, $topic);
        Topics::delete($topic['id']);
        return array('message' => $removed ? 'Тема удалена, раздача удалена из torrent-клиента.' : 'Тема удалена.') + $this->doOverview();
    }

    //check one topic now
    private function doTopicCheck(): array
    {
        return $this->startRun(array('topic' => isset($this->in['id']) ? (int)$this->in['id'] : 0));
    }

    // ------------------------------------------------------------------- users

    private function doUserAdd(): array
    {
        $tracker = $this->str('tracker');
        $name = $this->str('name');
        if ( ! Registry::watchesUsers($tracker))
            $this->fail('Выберите трекер.');
        if ( ! Registry::ready($tracker))
            $this->fail('Сначала укажите учётные данные для '.$tracker.' на странице «Трекеры».');
        if ($name === '')
            $this->fail('Укажите имя пользователя.');
        if (Users::exists($tracker, $name))
            $this->fail('Этот пользователь уже отслеживается.');
        Users::add($tracker, $name);
        return array('message' => 'Пользователь добавлен. Его раздачи появятся после следующей проверки.') + $this->doOverview();
    }

    private function doUserDelete(): array
    {
        Users::delete(isset($this->in['id']) ? $this->in['id'] : 0);
        return $this->doOverview();
    }

    private function foundFilter(): callable
    {
        $id = isset($this->in['id']) ? $this->in['id'] : 0;
        return function ($f) use ($id) { return $f['id'] == $id; };
    }

    //download the torrent once (on the next check)
    private function doFoundDownload(): array
    {
        Users::changeFound($this->foundFilter(), array('accepted' => TRUE, 'unread' => FALSE));
        return array('message' => 'Раздача будет скачана при следующей проверке.') + $this->doOverview();
    }

    //monitor the topic permanently
    private function doFoundTrack(): array
    {
        $items = Users::found($this->foundFilter());
        if (empty($items))
            $this->fail('Раздача не найдена.');
        if (Topics::find($items[0]['tracker'], $items[0]['topicId']) === NULL)
            Topics::add(array('tracker' => $items[0]['tracker'], 'topicId' => $items[0]['topicId'], 'name' => $items[0]['title']));
        Users::changeFound($this->foundFilter(), array('unread' => FALSE));
        return array('message' => 'Тема добавлена в отслеживаемые.') + $this->doOverview();
    }

    private function doFoundDismiss(): array
    {
        Users::changeFound($this->foundFilter(), array('unread' => FALSE));
        return $this->doOverview();
    }

    private function doFoundClear(): array
    {
        $user = isset($this->in['userId']) ? $this->in['userId'] : 0;
        Users::changeFound(function ($f) use ($user) { return $f['userId'] == $user; }, array('unread' => FALSE));
        return $this->doOverview();
    }

    // ---------------------------------------------------------------- trackers

    private function doTrackerSave(): array
    {
        $name = $this->str('name');
        if ( ! Registry::has($name))
            $this->fail('Неизвестный трекер.');
        $was = Accounts::get($name) + array('timezone' => Accounts::timezone($name), 'cookie' => Accounts::cookie($name),
            'proxy' => isset(Accounts::proxies()[$name]) ? json_encode(Accounts::proxies()[$name]) : '');
        $fields = array('login' => $this->str('login'), 'passkey' => $this->str('passkey'), 'address' => $this->str('address'), 'timezone' => $this->str('timezone'));
        if ($fields['timezone'] !== '' && ! Time::valid($fields['timezone']))
            $this->fail('Неизвестный часовой пояс: '.$fields['timezone']);
        $password = isset($this->in['password']) ? (string)$this->in['password'] : '';
        //the saved password is not sent to the browser: an empty field means "do not change"
        if ($password !== '')
            $fields['password'] = $password;
        elseif ($this->flag('clearPassword') || $fields['login'] === '')
            $fields['password'] = '';
        foreach (preg_split('/[,;]+/', $fields['address'], -1, PREG_SPLIT_NO_EMPTY) as $address)
            if ( ! preg_match('~^(https?://)?[a-z0-9][a-z0-9.\-]*\.[a-z]{2,}(:\d+)?/?$~i', trim($address)))
                $this->fail('Адрес трекера указан неверно: '.trim($address));
        Accounts::set($name, $fields);

        //cookie pasted manually (login with a captcha); changing the login or password resets the previous session
        $cookie = isset($this->in['cookie']) ? trim((string)$this->in['cookie']) : '';
        if ($cookie !== '' || $password !== '' || $this->flag('clearCookie'))
            Accounts::setCookie($name, $cookie);

        $proxies = Accounts::proxies();
        $mode = $this->str('proxy', 'default');
        if ($mode == 'off')
            $proxies[$name] = array('use' => 'no');
        elseif ($mode == 'own')
        {
            $proxies[$name] = array('use' => 'yes');
            if ($this->str('proxyAddress') !== '')
                $proxies[$name] += array('address' => $this->str('proxyAddress'), 'type' => $this->str('proxyType', 'SOCKS5'));
        }
        else
            unset($proxies[$name]);
        Accounts::setProxies($proxies);
        App::resetHttp();
        Registry::reset();
        Warnings::clear($name);

        $now = Accounts::get($name) + array('timezone' => Accounts::timezone($name), 'cookie' => Accounts::cookie($name),
            'proxy' => isset($proxies[$name]) ? json_encode($proxies[$name]) : '');
        $changes = array();
        foreach (array('login' => 'логин', 'password' => 'пароль', 'passkey' => 'passkey', 'cookie' => 'cookie', 'proxy' => 'прокси') as $key => $title)
            if ($was[$key] !== $now[$key])
                $changes[] = $title.($now[$key] === '' ? ($key == 'proxy' ? ': как в общих настройках' : ' удалён') : ' изменён');
        foreach (array('address' => 'адрес', 'timezone' => 'часовой пояс') as $key => $title)
            if ($was[$key] !== $now[$key])
                $changes[] = $title.': '.($was[$key] === '' ? 'по умолчанию' : $was[$key]).' → '.($now[$key] === '' ? 'по умолчанию' : $now[$key]);
        if ( ! empty($changes))
            Journal::add('tracker', 'Трекер '.$name.' (интерфейс): '.implode(', ', $changes));
        return array('message' => 'Сохранено.') + $this->doOverview();
    }

    //removes the login, password, passkey and the saved session of the tracker; the address and proxy stay
    private function doTrackerForget(): array
    {
        $name = $this->str('name');
        if ( ! Registry::has($name))
            $this->fail('Неизвестный трекер.');
        Accounts::set($name, array('login' => '', 'password' => '', 'passkey' => ''));
        Accounts::setCookie($name, '');
        Journal::add('tracker', 'Трекер '.$name.' (интерфейс): учётные данные удалены');
        App::resetHttp();
        Registry::reset();
        Warnings::clear($name);
        return array('message' => 'Учётные данные '.$name.' удалены.') + $this->doOverview();
    }

    //tries to log in to the tracker with the saved credentials; a tracker that is used without
    //signing in is opened instead, so that the check always says whether the tracker works
    private function doTrackerTest(): array
    {
        $name = $this->str('name');
        if ( ! Registry::has($name))
            $this->fail('Неизвестный трекер.');
        @set_time_limit(240);
        $guest = ! Registry::needsAccount($name) || (Registry::accountOptional($name) && ! Registry::hasAccount($name));
        try
        {
            if ($guest)
                Registry::get($name)->reach();
            else
                Registry::get($name)->login();
        }
        catch (TrackerException $e)
        {
            $this->fail(Messages::text($e->getMessage()));
        }
        catch (\Throwable $e)
        {
            $this->fail('Ошибка: '.$e->getMessage());
        }
        if ($guest)
            return array('message' => $name.' отвечает. '.(Registry::needsAccount($name) ? 'Учётные данные не заданы: трекер проверяется без входа.' : 'Вход ему не нужен.'))
                + $this->doOverview();
        return array('message' => 'Вход на '.$name.' выполнен.') + $this->doOverview();
    }

    // ---------------------------------------------------------------- settings

    private function doSettingsSave(): array
    {
        $values = array();
        foreach (self::SETTINGS as $key)
        {
            if ( ! isset($this->in[$key]) || ! is_scalar($this->in[$key]))
                continue;
            $value = is_bool($this->in[$key]) ? ($this->in[$key] ? '1' : '0') : trim((string)$this->in[$key]);
            $values[$key] = $value;
        }
        if (isset($values['serverAddress']) && $values['serverAddress'] !== '')
            $values['serverAddress'] = rtrim($values['serverAddress'], '/').'/';
        foreach (array('httpTimeout' => 1, 'stopAfterDays' => 0) as $key => $min)
            if (isset($values[$key]))
                $values[$key] = (string)max($min, (int)$values[$key]);
        //empty - the default; otherwise within bounds a tracker and a small computer can bear
        if (isset($values['httpConcurrency']) && $values['httpConcurrency'] !== '')
            $values['httpConcurrency'] = (string)min(50, max(1, (int)$values['httpConcurrency']));
        if (isset($values['journalSize']))
            $values['journalSize'] = (string)min(100000, max(0, (int)$values['journalSize']));
        if (isset($values['debugKeep']))
            $values['debugKeep'] = (string)min(100, max(1, (int)$values['debugKeep'] ?: 10));
        if (isset($values['httpSites']))
            $values['httpSites'] = (string)min(10, max(1, (int)$values['httpSites'] ?: 3));
        if (isset($values['dataFileMode']) && $values['dataFileMode'] !== '' && ! Files::validMode($values['dataFileMode']))
            $this->fail('Права на файлы данных: три восьмеричные цифры, первая — 6 или 7 (например, 640). Пусто — по умолчанию.');
        if (isset($values['updateChannel']) && ! in_array($values['updateChannel'], array('stable', 'beta', 'dev'), TRUE))
            $this->fail('Неизвестный канал обновлений.');
        if (isset($values['trackerTimezone']) && ! Time::valid($values['trackerTimezone']))
            $this->fail('Неизвестный часовой пояс: '.$values['trackerTimezone']);
        if (isset($values['auth']) && $values['auth'] == '1' && (string)Settings::get('password') === '')
            $this->fail('Сначала задайте пароль.');

        $channel = Release::channel();
        $before = Settings::all();
        //the files are written with the new access mode at once, this one included
        if (isset($values['dataFileMode']))
            Files::setMode($values['dataFileMode']);
        Settings::setMany($values);
        if (isset($values['dataFileMode']))
            Files::setMode($values['dataFileMode']);
        App::resetHttp();
        Journal::settings($before, Settings::all());
        //what was known about a solver does not describe another one
        if ((string)Settings::get('flaresolverrUrl') === '')
            State::forgetService('solver');

        //another update channel: its newest version is installed even if it is lower than the installed one.
        //Switching automatic updates off is not a request to go back to the regular releases.
        $message = 'Настройки сохранены.';
        if (Release::channel() != $channel)
        {
            State::setChannelChanged(Settings::on('autoUpdate'));
            State::setUpdateNotified(FALSE);
            $release = Release::latest(TRUE);
            if (Release::isDowngrade($release))
                $message .= ' Канал обновлений изменён: будет установлена версия '.$release['version'].', она не выше текущей '.App::versionLabel().'.';
            elseif (Release::isNewer($release))
                $message .= ' Канал обновлений изменён: будет установлена версия '.$release['version'].'.';
        }
        return array('message' => $message) + $this->doOverview();
    }

    private function doSettingsPassword(): array
    {
        $password = isset($this->in['password']) ? (string)$this->in['password'] : '';
        if (strlen($password) < 4)
            $this->fail('Пароль должен быть не короче 4 символов.');
        if (Auth::required() && ! Auth::passwordValid(isset($this->in['current']) ? (string)$this->in['current'] : ''))
            $this->fail('Текущий пароль указан неверно.');
        Auth::setPassword($password);
        Settings::set('auth', '1');
        $_SESSION['in'] = TRUE;
        Journal::add('access', 'Пароль входа изменён');
        return array('message' => 'Пароль изменён.') + $this->doOverview();
    }

    //a new API key is shown once
    private function doSettingsApikey(): array
    {
        $key = bin2hex(random_bytes(32));
        Settings::set('ApiKey', $key);
        Journal::add('access', 'Ключ API создан заново');
        return array('key' => $key, 'message' => 'Создан новый ключ API. Прежний больше не действует.') + $this->doOverview();
    }

    private function doSettingsShowkey(): array
    {
        return array('key' => (string)Settings::get('ApiKey'));
    }

    private static function sentence(string $text): string
    {
        return function_exists('mb_strtoupper') ? mb_strtoupper(mb_substr($text, 0, 1)).mb_substr($text, 1).'.' : ucfirst($text).'.';
    }

    // ---------------------------------------------------------------- notifiers

    // Adds a notifier or changes one. "default" and "system" give it the roles; with "check" a test
    // message is sent right away: there is no other way to find out whether the address and keys work.
    private function doNotifierSave(): array
    {
        $id = isset($this->in['id']) && $this->in['id'] !== '' && $this->in['id'] !== NULL ? (int)$this->in['id'] : NULL;
        $saved = Notifiers::save(array('name' => $this->str('name'), 'service' => $this->str('service'), 'address' => $this->str('address')), $id);
        if (is_string($saved))
            $this->fail($saved);
        if ($this->flag('default'))
            Notifiers::setRole('default', $saved);
        if ($this->flag('system'))
            Notifiers::setRole('system', $saved);
        $after = Notifiers::get($saved);
        $message = $id === NULL ? 'Получатель уведомлений «'.$after['name'].'» добавлен.' : 'Сохранено.';
        if ($this->flag('check'))
        {
            list($ok, $text) = Notifications::check($after['service'], $after['address']);
            Journal::add('service', 'Получатель уведомлений «'.$after['name'].'» проверен (интерфейс): '.$text);
            if ( ! $ok)
                return array('message' => $message.' Но пробное сообщение не прошло: '.$text.'. Проверьте адрес или ключи.', 'failed' => TRUE, 'saved' => $saved) + $this->doOverview();
            $message .= ' '.self::sentence($text);
        }
        return array('message' => $message, 'saved' => $saved) + $this->doOverview();
    }

    //gives a notifier a role: default (topics that name none) or system (errors, versions, the start)
    private function doNotifierRole(): array
    {
        $role = $this->str('role');
        if ( ! Notifiers::setRole($role, isset($this->in['id']) ? $this->in['id'] : NULL))
            $this->fail('Такого получателя уведомлений нет.');
        return array('message' => $role == 'default' ? 'Основной получатель уведомлений изменён.' : 'Получатель системных уведомлений изменён.') + $this->doOverview();
    }

    //removes a notifier; the topics that named it follow the default one
    private function doNotifierDelete(): array
    {
        $notifier = Notifiers::get(isset($this->in['id']) ? $this->in['id'] : NULL);
        if ($notifier === NULL)
            $this->fail('Такого получателя уведомлений нет.');
        $moved = (int)Notifiers::delete($notifier['id']);
        return array('message' => 'Получатель уведомлений «'.$notifier['name'].'» удалён.'
            .($moved > 0 ? ' Тем, которые перешли к основному получателю: '.$moved.'.' : '')) + $this->doOverview();
    }

    // What one torrent client says about the torrents of the topics passed to it: for the page of
    // topics, which asks every client in a request of its own, all at once.
    // supported - the client can tell; answered - it did; torrents - topic id => its torrent
    // (state "missing": the topic was passed to the client, and the client no longer has it).
    // A client that does not answer is not an event of the journal: this is asked whenever the page is opened.
    private function doClientStatus(): array
    {
        //the requests of one page are answered one after another while the session is held
        if (session_status() === PHP_SESSION_ACTIVE)
            session_write_close();
        $record = Clients::enabled() ? Clients::get(isset($this->in['id']) ? $this->in['id'] : NULL) : NULL;
        $result = array('id' => $record !== NULL ? (int)$record['id'] : NULL, 'client' => $record !== NULL ? $record['name'] : NULL,
            'supported' => FALSE, 'answered' => FALSE, 'error' => '', 'time' => date('Y-m-d H:i:s'),
            'timeUtc' => Time::serverUtc(date('Y-m-d H:i:s')), 'torrents' => new \stdClass());
        if ($record === NULL)
            return $result;
        $name = $record['name'];
        try
        {
            $client = Clients::open($record);
            if ($client instanceof \TorrentMonitor\Client\HttpClientBase)
                $client->hurry(6);
            $statuses = $client->statuses();
        }
        catch (\TorrentMonitor\Client\ClientException $e)
        {
            return array('supported' => TRUE, 'error' => $e->getMessage() == 'log_passwd'
                ? '«'.$name.'» не принимает логин или пароль: состояние раздач неизвестно.' : '«'.$name.'» не отвечает: состояние раздач неизвестно.') + $result;
        }
        if ($statuses === NULL)
            return $result;
        $torrents = array();
        foreach (Topics::all() as $topic)
        {
            $hash = strtolower((string)$topic['hash']);
            $own = Clients::forTopic($topic);
            if ($hash !== '' && $own !== NULL && (int)$own['id'] === (int)$record['id'])
                $torrents[(string)$topic['id']] = isset($statuses[$hash]) ? $statuses[$hash] : array('state' => 'missing');
        }
        return array('supported' => TRUE, 'answered' => TRUE, 'torrents' => empty($torrents) ? new \stdClass() : $torrents) + $result;
    }

    // ---------------------------------------------------------------- torrent clients

    //adds a torrent client or changes one; with "check" the connection is tried right away
    private function doClientSave(): array
    {
        $id = isset($this->in['id']) && $this->in['id'] !== '' && $this->in['id'] !== NULL ? (int)$this->in['id'] : NULL;
        $fields = array('name' => $this->str('name'), 'type' => $this->str('type'), 'address' => $this->str('address'), 'login' => $this->str('login'),
            'path' => $this->str('path'), 'category' => $this->str('category'));
        //the saved password is not sent to the browser: an empty field means "do not change"
        $password = isset($this->in['password']) ? (string)$this->in['password'] : '';
        if ($password !== '' || $id === NULL)
            $fields['password'] = $password;
        elseif ($this->flag('clearPassword'))
            $fields['password'] = '';
        $before = $id !== NULL ? Clients::get($id) : NULL;
        $saved = Clients::save($fields, $id);
        if (is_string($saved))
            $this->fail($saved);
        //what the client said about itself does not describe another one
        $after = Clients::get($saved);
        if ($before !== NULL && ($before['address'] !== $after['address'] || $before['type'] !== $after['type']))
            State::forgetService('client:'.$saved);
        if ($this->flag('default'))
            Clients::setDefault($saved);
        App::resetHttp();
        $message = $id === NULL ? 'Torrent-клиент «'.$after['name'].'» добавлен.' : 'Сохранено.';
        if ($this->flag('check'))
        {
            $problem = Health::clientProblem($after);
            if ($problem !== NULL)
                return array('message' => $message.' Но подключиться не удалось: '.$problem, 'failed' => TRUE, 'saved' => $saved) + $this->doOverview();
            About::seeClient($after);
            $seen = State::service('client:'.$saved);
            $message .= ' Подключение к '.$after['type'].($seen !== NULL && $seen['version'] !== '' ? ' '.$seen['version'] : '').' работает.';
        }
        return array('message' => $message, 'saved' => $saved) + $this->doOverview();
    }

    private function doClientDefault(): array
    {
        if ( ! Clients::setDefault(isset($this->in['id']) ? $this->in['id'] : NULL))
            $this->fail('Такого torrent-клиента нет.');
        return array('message' => 'Основной torrent-клиент изменён.') + $this->doOverview();
    }

    // Removes a torrent client. Topics that name it are given to another one first (moveTo), or
    // the removal is refused: a topic must not lose its client behind the user's back.
    private function doClientDelete(): array
    {
        $client = Clients::get(isset($this->in['id']) ? $this->in['id'] : NULL);
        if ($client === NULL)
            $this->fail('Такого torrent-клиента нет.');
        $own = array();
        foreach (Topics::all() as $topic)
            if ($topic['client'] !== NULL && (int)$topic['client'] === (int)$client['id'])
                $own[] = $topic['id'];
        //topics that follow the default client follow the next default one
        $moveTo = isset($this->in['moveTo']) && $this->in['moveTo'] !== '' ? Clients::get($this->in['moveTo']) : NULL;
        if ( ! empty($own) && ($moveTo === NULL || (int)$moveTo['id'] === (int)$client['id']))
            $this->fail('К этому клиенту привязаны темы: '.count($own).'. Выберите клиент, которому их передать.', 409);
        if ( ! empty($own))
        {
            $changes = array();
            foreach ($own as $id)
                $changes[$id] = array('client' => (int)$moveTo['id']);
            Topics::updateMany($changes);
            Journal::add('topic', 'Темы клиента «'.$client['name'].'» переданы клиенту «'.$moveTo['name'].'» (интерфейс): '.count($own));
        }
        Clients::delete($client['id']);
        State::forgetService('client:'.$client['id']);
        Warnings::clear($client['name']);
        App::resetHttp();
        return array('message' => 'Torrent-клиент «'.$client['name'].'» удалён.') + $this->doOverview();
    }

    // The copies of the data files that can be brought back: for the «Состояние» page
    private function doDataCopies(): array
    {
        $copies = array();
        foreach (array_keys(Files::COPIED) as $name)
            foreach (Files::copies($name) as $copy)
                $copies[] = $copy + array('timeUtc' => Time::serverUtc($copy['time']));
        return array('copies' => $copies);
    }

    // Brings a data file back from a copy while nothing is damaged: a mistake noticed later
    // (topics removed, settings changed). A damaged file is restored before this, without a password.
    private function doDataRestore(): array
    {
        $file = $this->str('file');
        $copy = $this->str('copy');
        if ( ! isset(Files::COPIED[$file]) || ! in_array($copy, \TorrentMonitor\Storage\JsonStore::COPIES, TRUE))
            $this->fail('Такой копии нет.', 422);
        if ( ! Files::restore($file, $copy))
            $this->fail('Вернуть файл из этой копии не удалось.', 409);
        return array('message' => 'Файл '.$file.' возвращён из копии. Прежний сохранён как '.$file.'.replaced.', 'reload' => TRUE);
    }

    //checks the connection to a saved torrent client
    private function doClientTest(): array
    {
        $client = Clients::get(isset($this->in['id']) ? $this->in['id'] : NULL);
        if ($client === NULL)
            $this->fail('Такого torrent-клиента нет.');
        $problem = Health::clientProblem($client);
        if ($problem !== NULL)
            $this->fail($problem);
        //the client has just answered: what it says about itself is remembered for the log
        About::seeClient($client);
        $seen = State::service('client:'.$client['id']);
        return array('message' => 'Подключение к '.$client['type'].($seen !== NULL && $seen['version'] !== '' ? ' '.$seen['version'] : '').' работает.') + $this->doOverview();
    }

    //«Скопировать сведения»: what TorrentMonitor runs with, as text for a bug report
    private function doAbout(): array
    {
        return array('text' => implode("\n", About::lines()));
    }

    //«Сохранить и проверить подключение» of the network settings
    private function doNetworkTest(): array
    {
        @set_time_limit(120);
        if (session_status() === PHP_SESSION_ACTIVE)
            session_write_close();
        App::resetHttp();
        $failed = array();
        $passed = array();
        foreach (Health::networkCheck() as $line)
        {
            if ($line[0] === FALSE)
                $failed[] = $line[1];
            else
                $passed[] = $line[1];
        }
        if ( ! empty($failed))
            $this->fail(implode(' ', array_merge($failed, $passed)));
        return array('message' => implode(' ', $passed));
    }

    // ------------------------------------------------------------------ status

    private function doWarningsClear(): array
    {
        $source = $this->str('source');
        foreach ($source !== '' ? array($source) : array_keys(Warnings::counts()) as $name)
            Warnings::clear($name);
        return $this->doOverview();
    }

    private function doHealth(): array
    {
        @set_time_limit(120);
        return array('groups' => Health::report());
    }

    private function doRun(): array
    {
        //«Проверить сейчас»: a new version is looked for now too, and installed if updates are automatic
        return $this->startRun(array('fresh' => TRUE));
    }

    private function startRun(array $options): array
    {
        $options['by'] = 'manual';
        if (Lock::busy())
            return array('message' => 'Проверка уже выполняется.', 'running' => TRUE);
        if (Launcher::start($options) === NULL)
        {
            //wait until the run takes the lock so that the interface shows "running" right away
            for ($i = 0; $i < 20 && ! Lock::busy(); $i++)
                usleep(100000);
            return array('message' => 'Проверка запущена.', 'running' => TRUE);
        }
        //a background run is impossible: perform the check within this request
        @set_time_limit(0);
        ignore_user_abort(TRUE);
        if (session_status() === PHP_SESSION_ACTIVE)
            session_write_close();
        (new Runner(function ($line) { }, $options))->run();
        return array('message' => 'Проверка выполнена.', 'running' => FALSE) + $this->doOverview();
    }

    //log of the last run
    //how many detailed lines the page gets at most: the newest ones
    const DETAIL_LINES = 20000;

    // The log as the page shows it: the events of the journal and, while the detailed log is kept,
    // the lines of the kept check runs among them, everything in the order it happened.
    // lines - array(time on the clock of the server, kind, text); the kind of a detailed line is "detail".
    // The text carries the marks of private values (see Privacy): the page shows or hides them.
    // The page asks again and again while it is open (see "known"): it names the state of the log it
    // has, and gets "unchanged" instead of the lines while nothing was written since.
    private function doJournal(): array
    {
        //values that lines written before the marks existed may name: the page hides those too
        $known = array();
        foreach (array('flaresolverrUrl', 'proxyAddress', 'serverAddress') as $key)
            if ((string)Settings::get($key) !== '')
                $known[] = array('a', About::withoutLogin((string)Settings::get($key)));
        foreach (Clients::all() as $client)
            $known[] = array('a', About::withoutLogin((string)$client['address']));

        //the state of the log: its files, their sizes and when they were written. Taken before
        //the files are read: a line written meanwhile is then fetched by the next request.
        clearstatcache();
        $files = array(Journal::file());
        foreach (Runner::logs() as $n)
            $files[] = Runner::logFile($n);
        $state = array($known);
        foreach ($files as $file)
            $state[] = array(basename($file), (int)@filesize($file), (int)@filemtime($file));
        $stamp = md5((string)json_encode($state));
        if ($this->str('known') !== '' && $this->str('known') === $stamp)
            return array('unchanged' => TRUE, 'stamp' => $stamp, 'running' => Lock::busy());

        $detail = array();
        foreach (array_reverse(Runner::logs()) as $n)
        {
            $time = '';
            foreach (explode("\n", rtrim((string)@file_get_contents(Runner::logFile($n)), "\n")) as $line)
            {
                if (preg_match('/^\[(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)\] (.*)$/su', $line, $m))
                {
                    $time = $m[1];
                    $detail[] = array($time, 'detail', $m[2]);
                }
                elseif ($time !== '' && $line !== '')
                    $detail[] = array($time, 'detail', $line);
            }
        }
        $cut = count($detail) > self::DETAIL_LINES;
        if ($cut)
            $detail = array_slice($detail, -self::DETAIL_LINES);

        //both lists are in the order of time: one pass joins them; of two lines of one second
        //the detailed one goes first, so that the result of a run follows what the run did
        $events = Journal::all();
        $lines = array();
        $i = 0;
        foreach ($events as $event)
        {
            while ($i < count($detail) && strcmp($detail[$i][0], $event[0]) <= 0)
                $lines[] = $detail[$i++];
            $lines[] = $event;
        }
        while ($i < count($detail))
            $lines[] = $detail[$i++];

        return array('lines' => $lines, 'cut' => $cut, 'detailed' => ! empty($detail), 'known' => $known, 'stamp' => $stamp,
            //the lines are stamped on the server's clock: with its offset from UTC the page shows them on the browser's
            'offset' => (int)date('Z'), 'running' => Lock::busy());
    }

    // «Очистить» on the page of the log: the journal of events and the detailed logs of the check
    // runs, which the page shows as one. The log of a run that is going on is being written and stays.
    private function doJournalClear(): array
    {
        $running = Lock::busy();
        foreach (Runner::logs() as $n)
            if ( ! $running || $n > 0)
                @unlink(Runner::logFile($n));
        Journal::clear();
        $this->in['known'] = '';
        return array('message' => 'Журнал очищен.'.($running ? ' Подробный журнал идущей проверки оставлен.' : '')) + $this->doJournal();
    }

    private function doRunLog(): array
    {
        //which of the kept logs: 0 - the last run; 'full' - the whole file, to be saved
        $n = max(0, (int)(isset($this->in['n']) ? $this->in['n'] : 0));
        $log = \TorrentMonitor\Privacy::plain((string)@file_get_contents(Runner::logFile($n)));
        $runs = array();
        foreach (Runner::logs() as $i)
        {
            //a run is named by when it began: the stamp of its first line
            $first = (string)@file_get_contents(Runner::logFile($i), FALSE, NULL, 0, 21);
            $time = preg_match('/^\[(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)\]/', $first, $m) ? $m[1] : date('Y-m-d H:i:s', (int)@filemtime(Runner::logFile($i)));
            $runs[] = array('n' => $i, 'time' => $time, 'timeUtc' => Time::serverUtc($time), 'size' => (int)@filesize(Runner::logFile($i)));
        }
        //the lines are stamped on the server's clock: with its offset from UTC the page shows them on the browser's
        return array('running' => Lock::busy(), 'log' => empty($this->in['full']) && strlen($log) > 200000 ? substr($log, -200000) : $log,
            'cut' => empty($this->in['full']) && strlen($log) > 200000, 'offset' => (int)date('Z'), 'runs' => $runs, 'n' => $n);
    }

    private function doUpdateCheck(): array
    {
        $release = Release::latest(TRUE);
        return array('message' => Release::isNewer($release) ? 'Доступна версия '.$release['version'].'.' : 'Установлена последняя версия.') + $this->doOverview();
    }

    private function doUpdateInstall(): array
    {
        @set_time_limit(600);
        ob_start();
        $ok = Updater::main();
        $output = trim(html_entity_decode(strip_tags(str_replace(array('<br />', '<br>'), "\n", (string)ob_get_clean())), ENT_QUOTES, 'UTF-8'));
        if ( ! $ok)
            $this->fail($output !== '' ? $output : 'Обновление не выполнено.');
        return array('message' => 'Обновление установлено. Страница будет перезагружена.', 'output' => $output, 'reload' => TRUE);
    }
}
