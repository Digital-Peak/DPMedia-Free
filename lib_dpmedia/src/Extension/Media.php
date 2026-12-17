<?php
/**
 * @package   DPMedia
 * @copyright Copyright (C) 2021 Digital Peak GmbH. <https://www.digital-peak.com>
 * @license   https://www.gnu.org/licenses/gpl-3.0.html GNU/GPL
 */

namespace DigitalPeak\Library\DPMedia\Extension;

use DigitalPeak\Library\DPMedia\Adapter\CacheFactoryAwareInterface;
use DigitalPeak\Library\DPMedia\Adapter\MimeTypeMapping;
use DigitalPeak\Library\DPMedia\Adapter\ResizeEventMediaTrait;
use DigitalPeak\ThinHTTP\ClientInterface;
use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Uri\Uri;
use Joomla\Component\Media\Administrator\Adapter\AdapterInterface;
use Joomla\Component\Media\Administrator\Event\MediaProviderEvent;
use Joomla\Component\Media\Administrator\Event\OAuthCallbackEvent;
use Joomla\Component\Media\Administrator\Provider\ProviderInterface;
use Joomla\Database\DatabaseAwareInterface;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Event\SubscriberInterface;
use Joomla\Registry\Registry;

class Media extends CMSPlugin implements SubscriberInterface, ProviderInterface, DatabaseAwareInterface
{
	use ResizeEventMediaTrait;
	use DatabaseAwareTrait;

	public static function getSubscribedEvents(): array
	{
		return [
			'onSetupProviders'          => 'setupProviders',
			'onFileSystemOAuthCallback' => 'storeRefreshToken',
			'onContentBeforeSave'       => 'beforeSave'
		];
	}

	protected $autoloadLanguage = true;

	protected string $name;

	public function __construct(
		protected ClientInterface $http,
		protected MimeTypeMapping $mimeTypeMapping,
		protected CacheControllerFactoryInterface $cacheFactory,
		array $config = []
	) {
		parent::__construct($config);

		$this->name = strtolower((new \ReflectionClass($this))->getShortName());
	}

	/**
	 * Get a new folder configuration on an auth callback for the given uri. A new access token
	 * can be fetched here.
	 */
	protected function getFolderConfiguration(string $uri, array $params): ?\stdClass
	{
		return null;
	}

	public function setupProviders(MediaProviderEvent $event): void
	{
		$event->getProviderManager()->registerProvider($this);
	}

	public function storeRefreshToken(OAuthCallbackEvent $event): void
	{
		// The event is triggered for all loaded filesystem plugins, only handle the own one
		if ($event->getContext() !== 'dp' . $this->name) {
			return;
		}

		$uri = isset($_SERVER['HTTP_HOST']) ? Uri::getInstance() : Uri::getInstance('http://localhost');
		if (filter_var($uri->getHost(), FILTER_VALIDATE_IP)) {
			$uri->setHost('localhost');
		}
		$currentHost = $uri->getHost();

		$event->setArgument('result', ['action' => 'redirect', 'redirect_uri' => $this->getSafeRedirectUrl((string)($_COOKIE['dp_url'] ?? ''), $currentHost)]);

		// Storing a new folder changes the plugin configuration
		if (!$this->canEditConfiguration()) {
			$event->setArgument('result', [
				'action'       => 'redirect',
				'redirect_uri' => 'index.php?option=com_media',
				'message'      => $this->getApplication() instanceof CMSApplicationInterface ? $this->getApplication()->getLanguage()->_('JERROR_ALERTNOAUTHOR') : '',
				'message_type' => 'error'
			]);
			return;
		}

		// Make sure this callback was actually initiated by the current browser and not forged/replayed by a third party
		$state = $event->getInput()->getString('state', '');
		if ($state === '' || !hash_equals((string)($_COOKIE['dp_state'] ?? ''), $state)) {
			$this->clearCookie('dp_state');
			return;
		}

		$uri = $uri->toString(['scheme', 'host', 'port', 'path']) . '?option=com_media&task=plugin.oauthcallback&plugin=dp' . $this->name;

		$folders = $this->params->get('folders', new \stdClass());

		// Folders can be an empty array when all cleared
		if (\is_array($folders)) {
			$folders = new \stdClass();
		}

		$params = [];
		foreach ($_COOKIE as $key => $value) {
			if (!str_starts_with((string)$key, 'dp_')) {
				continue;
			}
			$params[str_replace('dp_', '', $key)] = $value;
		}
		$folder = $this->getFolderConfiguration($uri, $params);
		if (!$folder instanceof \stdClass) {
			return;
		}

		for ($i = 10; $i < 1000; $i++) {
			if (isset($folders->{'__field' . $i})) {
				continue;
			}
			$folders->{'__field' . $i} = $folder;
			break;
		}
		$this->params->set('folders', $folders);

		$query = $this->getDatabase()->getQuery(true)
			->update('#__extensions')
			->set('params =' . $this->getDatabase()->quote($this->params->toString()))
			->where('element =' . $this->getDatabase()->quote('dp' . $this->name))
			->where('type =' . $this->getDatabase()->quote('plugin'));
		$this->getDatabase()->setQuery($query);
		$this->getDatabase()->execute();


		// Clear cookies (dp_url and dp_state are cleared here too since they match the "dp_" prefix)
		foreach (array_keys($params) as $key) {
			$this->clearCookie('dp_' . $key);
		}
	}

	/**
	 * Sets a short living, http only cookie for the OAuth flow on the current path.
	 */
	protected function setFlowCookie(string $name, string $value): void
	{
		setcookie($name, $value, $this->getCookieOptions(time() + 600));
	}

	/**
	 * Removes the cookie with the given name.
	 */
	protected function clearCookie(string $name): void
	{
		setcookie($name, '', $this->getCookieOptions(time() - 3600));
	}

	private function getCookieOptions(int $expires): array
	{
		$path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
		$path = substr($path, 0, (strrpos($path, '/') ?: 0) + 1) ?: '/';

		return [
			'expires'  => $expires,
			'path'     => $path,
			'secure'   => Uri::getInstance()->isSsl(),
			'httponly' => true,
			'samesite' => 'Lax'
		];
	}

	/**
	 * Returns the given url when it is relative or points to the current host, a safe default otherwise.
	 * Used to avoid an open redirect through the "dp_url" cookie set before the OAuth flow starts.
	 */
	private function getSafeRedirectUrl(string $url, string $currentHost): string
	{
		$default = 'index.php?option=com_media';

		if ($url === '') {
			return $default;
		}

		// Backslashes and control characters are normalized by browsers and can be used to point to another host
		if (preg_match('/[\\\\\x00-\x1f]/', $url) || str_starts_with($url, '//')) {
			return $default;
		}

		$parts = parse_url($url);
		if ($parts === false) {
			return $default;
		}

		if (isset($parts['host']) && strcasecmp($parts['host'], $currentHost) !== 0) {
			return $default;
		}

		if (isset($parts['scheme']) && !\in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
			return $default;
		}

		return $url;
	}

	/**
	 * Returns if the current user is allowed to change the configuration of the plugin.
	 */
	protected function canEditConfiguration(): bool
	{
		$app  = $this->getApplication();
		$user = $app instanceof CMSApplicationInterface ? $app->getIdentity() : null;

		return $user !== null && ($user->authorise('core.admin') || $user->authorise('core.edit', 'com_plugins'));
	}

	public function getID()
	{
		return $this->_name;
	}

	public function getDisplayName()
	{
		$app = $this->getApplication();
		if (!$app instanceof CMSApplicationInterface) {
			return '';
		}

		return $app->getLanguage()->_('PLG_FILESYSTEM_DP' . strtoupper($this->name) . '_DEFAULT_NAME');
	}

	public function getAdapters(): array
	{
		$app = $this->getApplication();
		if (!$app instanceof CMSApplicationInterface) {
			return [];
		}

		$name = (new \ReflectionClass($this))->getShortName();

		$className = 'DigitalPeak\Plugin\Filesystem\\' . $name . '\Adapter\\' . $name . 'Adapter';
		$className .= class_exists($className . 'Writable') ? 'Writable' : '';

		$folders = $this->params->get('folders');
		if (!$folders) {
			return [];
		}

		if (\is_string($folders)) {
			$folders = json_decode($folders);
		}

		$data = [];
		foreach ($folders as $folder) {
			/** @var AdapterInterface $adapter */
			$adapter = new $className(new Registry($folder), $this->http, $this->mimeTypeMapping, $this->getDatabase(), $app);

			if ($adapter instanceof CacheFactoryAwareInterface) {
				$adapter->setCacheFactory($this->cacheFactory);
			}

			$data[$adapter->getAdapterName()] = $adapter;
		}

		return $data;
	}
}
