<?php
namespace Kanboard\Plugin\Kin;

use Kanboard\Core\Plugin\Base;
use Kanboard\Plugin\Kin\Api\Procedure;
use Kanboard\Plugin\Kin\Model\Contacts;
use Kanboard\Plugin\Kin\Model\FollowUp;
use Kanboard\Plugin\Kin\Model\McpTools;

class Plugin extends Base
{
    public function initialize()
    {
        $this->container['kinContacts'] = static fn ($c) => new Contacts($c);
        $this->container['kinFollowUp'] = static fn ($c) => new FollowUp($c);
        if (isset($this->container['api'])) {
            $this->api->getProcedureHandler()->withObject(new Procedure($this->container));
        }
        if (isset($this->container['hook'])) {
            $this->hook->on('template:header:dropdown', ['template'=>'Kin:kin/link']);
            $this->hook->on('kit:apps', fn () => [[
                'id'=>'kin.contacts', 'label'=>t('Kin'), 'icon'=>'address-book-o',
                'keywords'=>['contacts', 'follow up', 'birthdays', 'people'],
                'route'=>['KinController', 'index', 'plugin'=>'Kin'],
                'can'=>fn (array $user): bool => $this->helper->user->hasAccess('KinController', 'index'),
            ]]);
        }
    }

    public function onStartup()
    {
        if (strcasecmp((string)$this->router->getPlugin(), 'Kin') === 0) {
            foreach (['css','js'] as $type) {
                $this->hook->on('template:layout:'.$type, ['template'=>'plugins/Kin/Assets/kin.'.$type]);
            }
        }
    }

    /** Local handlers behind mcp-tools.json, called by McpServer when it is installed. */
    public function getMcpHandlers(): array
    {
        return (new McpTools($this->container))->handlers();
    }

    public function getPluginName() { return 'Kin'; }
    public function getPluginAuthor() { return 'Carmelo Santana'; }
    public function getPluginVersion() { return json_decode(file_get_contents(__DIR__.'/plugin.json'), true)['version']; }
    public function getCompatibleVersion() { return '>=1.2.47'; }
    public function getPluginDescription() { return t('Keep a private address book, log conversations and see who is due for a call.'); }
    public function getPluginHomepage() { return 'https://github.com/carmelosantana/kanboard-kin'; }
    public function getPluginLicense() { return 'MIT'; }
}
