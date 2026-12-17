<?php
/**
 * @package   DPMedia
 * @copyright Copyright (C) 2021 Digital Peak GmbH. <https://www.digital-peak.com>
 * @license   https://www.gnu.org/licenses/gpl-3.0.html GNU/GPL
 */

namespace DigitalPeak\Library\DPMedia\Adapter;

use Joomla\CMS\Uri\Uri;
use Joomla\Registry\Registry;

/**
 * Local media support trait for media adapters.
 */
trait LocalMediaTrait
{
	use DownloadMediaTrait;

	/**
	 * Fetch the url for the given path.
	 */
	abstract protected function fetchUrl(string $path): string;

	/**
	 * Returns the config.
	 */
	abstract protected function getConfig(): Registry;

	public function getUrl(string $path): string
	{
		if (!$this->getConfig()->get('local_media')) {
			return $this->fetchUrl($path);
		}

		$file = $this->getFile($path);

		// Files which are not allowed to be stored locally are served from the remote location
		if (!$this->isAllowedLocalExtension((string)$file->extension)) {
			return $this->fetchUrl($path);
		}

		return rtrim(Uri::root(), '/') . $this->download($file, $this->getConfig());
	}
}
