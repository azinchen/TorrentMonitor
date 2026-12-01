<?php
// Who is told about what: any number of notifiers, one of them the default (updates of the topics
// that name none), one the system (errors, new versions, the start); a topic may name its own
// notifier or nobody. Messages are received by a real Gotify server.
final class NotifiersTest extends IntegrationTestCase
{
    private function gotify($method, $path, $body = null)
    {
        $options = array('auth' => 'admin:'.Env::CLIENT_PASS);
        if ($body !== null)
            $options += array('body' => json_encode($body), 'headers' => array('Content-Type: application/json'));
        return Http::request($method, Env::GOTIFY.$path, $options);
    }

    // a place messages can be sent to: array(id of the application in Gotify, address for a notifier)
    private function inbox()
    {
        $application = $this->gotify('POST', '/application', array('name' => 'tm-'.uniqid()))['json'];
        return array($application['id'], Env::GOTIFY.';'.$application['token'], $application['token']);
    }

    // titles of the messages an inbox got
    private function received($inbox)
    {
        return array_column($this->gotify('GET', '/application/'.$inbox[0].'/message')['json']['messages'], 'title');
    }

    private function text($inbox)
    {
        return implode("\n", array_column($this->gotify('GET', '/application/'.$inbox[0].'/message')['json']['messages'], 'message'));
    }

    // adds a notifier through the interface and returns its id
    private function notifier($name, $inbox, $more = array())
    {
        $saved = Env::ui('notifier.save', array('name' => $name, 'service' => 'Gotify', 'address' => $inbox[1]) + $more)['json'];
        $this->assertTrue($saved['ok'], json_encode($saved, JSON_UNESCAPED_UNICODE));
        return $saved['saved'];
    }

    private function listed()
    {
        $list = array();
        foreach (Env::ui('overview')['json']['notifiers'] as $n)
            $list[$n['name']] = $n;
        return $list;
    }

    //changes the notifier of a topic the way its form does
    private function setNotifier($id, $notifier)
    {
        foreach (Env::ui('overview')['json']['topics'] as $t)
            if ($t['id'] == $id)
                return Env::ui('topic.save', array('id' => $id, 'name' => $t['name'], 'autoRename' => $t['autoRename'], 'path' => $t['path'],
                    'category' => $t['category'], 'script' => $t['script'], 'notifier' => $notifier))['json'];
        $this->fail('no topic '.$id);
    }

    public function testNotifiersAreAddedChangedAndRemoved()
    {
        $first = $this->inbox();
        $second = $this->inbox();

        // the first notifier has both roles
        $a = $this->notifier('Все', $first);
        $list = $this->listed();
        $this->assertSame(array(true, true), array($list['Все']['default'], $list['Все']['system']));

        // a second one gets the roles it is given
        $b = $this->notifier('Админ', $second, array('system' => true));
        $list = $this->listed();
        $this->assertSame(array(true, false), array($list['Все']['default'], $list['Все']['system']));
        $this->assertSame(array(false, true), array($list['Админ']['default'], $list['Админ']['system']));
        $this->assertTrue(Env::ui('notifier.role', array('id' => $b, 'role' => 'default'))['json']['ok']);
        $this->assertTrue($this->listed()['Админ']['default']);
        $this->assertTrue(Env::ui('notifier.role', array('id' => $a, 'role' => 'default'))['json']['ok']);

        // what cannot be saved
        $refused = function ($fields) { return Env::ui('notifier.save', $fields)['json']; };
        $this->assertStringContainsString('уже есть', $refused(array('name' => 'админ', 'service' => 'Gotify', 'address' => 'x;y'))['message']);
        $this->assertFalse($refused(array('name' => 'none', 'service' => 'Gotify', 'address' => 'x;y'))['ok'], 'the word the API uses for "nobody"');
        $this->assertFalse($refused(array('name' => 'Кто-то', 'service' => 'Pigeon', 'address' => 'x'))['ok']);
        $this->assertFalse($refused(array('name' => 'Кто-то', 'service' => 'Gotify', 'address' => ''))['ok']);
        $this->assertCount(2, $this->listed());

        // «Сохранить и проверить» sends a test message and says how it went
        $checked = Env::ui('notifier.save', array('id' => $b, 'name' => 'Админ', 'service' => 'Gotify', 'address' => $second[1], 'check' => true))['json'];
        $this->assertStringContainsString('Сообщение отправлено.', $checked['message']);
        $this->assertSame(array('Проверка.'), $this->received($second));
        $wrong = Env::ui('notifier.save', array('id' => $b, 'name' => 'Админ', 'service' => 'Gotify', 'address' => Env::GOTIFY.';wrong-token', 'check' => true))['json'];
        $this->assertTrue($wrong['failed']);
        $this->assertMatchesRegularExpression('/пробное сообщение не прошло: сервис не принял сообщение — HTTP 401/u', $wrong['message']);
        $incomplete = Env::ui('notifier.save', array('id' => $b, 'name' => 'Админ', 'service' => 'Gotify', 'address' => Env::GOTIFY, 'check' => true))['json'];
        $this->assertStringContainsString('адрес указан не полностью', $incomplete['message']);
        $this->assertTrue(Env::ui('notifier.save', array('id' => $b, 'name' => 'Админ', 'service' => 'Gotify', 'address' => $second[1]))['json']['ok']);

        // a topic names the second notifier; removing the notifier gives the topic back to the default one
        $this->loginToTracker();
        Env::setTopic(701, 'Тема со своим получателем', '11-Мар-26 09:15', 1);
        $topic = $this->trackTopic(701);
        $this->assertTrue($this->setNotifier($topic, (string)$b)['ok']);
        $this->assertSame($b, AppState::topic($topic)['notifier']);
        $this->assertSame(1, $this->listed()['Админ']['own']);
        $deleted = Env::ui('notifier.delete', array('id' => $b))['json'];
        $this->assertStringContainsString('перешли к основному получателю: 1', $deleted['message']);
        $this->assertNull(AppState::topic($topic)['notifier']);
        $list = $this->listed();
        $this->assertSame(array('Все'), array_keys($list));
        $this->assertTrue($list['Все']['system'], 'the role of the removed notifier is not left without one');

        // the journal names the notifiers, never their keys
        $journal = implode("\n", AppState::journal());
        $this->assertStringContainsString('Получатель уведомлений «Админ» добавлен (интерфейс): Gotify', $journal);
        $this->assertStringContainsString('Получатель уведомлений «Админ» удалён (интерфейс)', $journal);
        $this->assertStringNotContainsString($first[2], $journal);
        $this->assertStringNotContainsString($second[2], $journal);
    }

    public function testUpdatesGoToTheNotifierOfTheTopicAndSystemNewsToTheSystemOne()
    {
        $everyone = $this->inbox();
        $family = $this->inbox();
        $admin = $this->inbox();
        $this->notifier('Все', $everyone);
        $b = $this->notifier('Семья', $family);
        $this->notifier('Админ', $admin, array('system' => true));
        $this->assertTrue(Env::ui('settings.save', array('send' => true))['json']['ok']);

        $this->loginToTracker();
        AppState::useQbittorrent();
        Env::setTopic(711, 'Тема для всех', '11-Мар-26 09:15', 1);
        Env::setTopic(712, 'Тема для семьи', '11-Мар-26 09:15', 1);
        Env::setTopic(713, 'Тихая тема', '11-Мар-26 09:15', 1);
        $this->trackTopic(711);
        $own = $this->trackTopic(712);
        $this->assertTrue($this->setNotifier($own, (string)$b)['ok']);
        // the REST API names a notifier by its name, and nobody by "none"
        $quiet = Env::api('POST', 'torrents', array('json' => array('url' => self::TOPIC.'713', 'notifier' => 'none')));
        $this->assertSame(201, $quiet['status'], $quiet['body']);
        $unknown = Env::api('POST', 'torrents', array('json' => array('url' => self::TOPIC.'714', 'notifier' => 'Никто')));
        $this->assertSame(422, $unknown['status']);
        $this->assertStringContainsString('Есть: Все, Семья, Админ', $unknown['json']['message']);
        $views = array_column(Env::api('GET', 'torrents')['json']['data'], 'notifier', 'topicId');
        $this->assertSame(array('711' => 'Все', '712' => 'Семья', '713' => null), $views);

        Env::runEngine();

        $this->assertSame(array('Обновление.'), $this->received($everyone));
        $this->assertStringContainsString('Тема для всех', $this->text($everyone));
        $this->assertSame(array('Обновление.'), $this->received($family));
        $this->assertStringContainsString('Тема для семьи', $this->text($family));
        $this->assertSame(array(), $this->received($admin), 'nothing went wrong yet');
        $this->assertStringNotContainsString('Тихая тема', $this->text($everyone).$this->text($family));

        // an error is news for the system notifier only
        Env::fake(array('rutracker' => array('down' => true)));
        Env::runEngine();
        $this->assertContains('Предупреждение.', $this->received($admin));
        $this->assertNotContains('Предупреждение.', $this->received($everyone));
        $this->assertNotContains('Предупреждение.', $this->received($family));

        // switched off kinds are not told about
        Env::fake(array('rutracker' => array('down' => false)));
        $this->assertTrue(Env::ui('settings.save', array('notifyTopics' => false))['json']['ok']);
        Env::setTopic(711, 'Тема для всех', '12-Мар-26 09:15', 2);
        Env::runEngine();
        $this->assertSame(array('Обновление.'), $this->received($everyone), 'no second message');
    }

    public function testTheFirstCheckAfterAStartSaysSo()
    {
        $inbox = $this->inbox();
        $this->notifier('Админ', $inbox);
        $this->assertTrue(Env::ui('settings.save', array('send' => true))['json']['ok']);
        $file = getenv('TM_DATA_DIR').'/state.json';
        $another = function () use ($file) {
            $state = json_decode(file_get_contents($file), true);
            $state['startId'] = 'another-boot:1';
            file_put_contents($file, json_encode($state));
        };

        // the very first check has nothing to compare with
        Env::runEngine();
        $this->assertNotSame('', AppState::state()['startId'], 'the system tells one start from another here');
        $this->assertSame(array(), $this->received($inbox));

        // the server or the container was started since
        $another();
        Env::runEngine();
        $this->assertSame(array('Запуск.'), $this->received($inbox));
        $this->assertMatchesRegularExpression('/TorrentMonitor \S+.* запущен: сервер или контейнер начал работу \d{4}-\d\d-\d\d \d\d:\d\d:\d\d\./u', $this->text($inbox));
        $this->assertNotEmpty(array_filter(AppState::journal('run'), function ($l) { return strpos($l, 'запущен: сервер или контейнер') !== false; }));

        // said once
        Env::runEngine();
        $this->assertCount(1, $this->received($inbox));

        // and not at all when switched off
        $this->assertTrue(Env::ui('settings.save', array('notifyStart' => false))['json']['ok']);
        $another();
        Env::runEngine();
        $this->assertCount(1, $this->received($inbox));
    }
}
