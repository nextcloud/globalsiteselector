<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GlobalSiteSelector;

use JsonException;
use OCA\GlobalSiteSelector\Exceptions\LookupServerConfigurationException;
use OCP\Federation\ICloudIdManager;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

class Lookup {

	private readonly string $lookupServerUrl;

	public function __construct(
		private readonly IClientService $clientService,
		private readonly LoggerInterface $logger,
		private readonly ICloudIdManager $cloudIdManager,
		private readonly GlobalSiteSelector $gss,
		private readonly IConfig $config,
	) {
	}

	/**
	 * try to find the exact user at the lookup server, we allow to search for
	 * email addresses and federated cloud ids and internal UIDs.
	 *
	 * @return string the url of the server where the user is located
	 */
	public function search(string &$uid, bool $matchUid = false): string {
		$location = '';

		try {
			$search = $uid;
			$this->sanitizeUid($search);
			$body = $this->queryLookupServer($search, $matchUid ? ['userid'] : []);
			if (($body['federationId'] ?? '') !== '') {
				$uid = $body['userid']['value'] ?? $uid;
				$location = $this->getUserLocation($body['federationId'], $uid);
				$this->logger->debug('search: location for ' . $uid . ' is ' . $location);
			} else {
				$this->logger->debug('search: federationId not set for ' . $uid . ' ' . json_encode($body));
			}
		} catch (LookupServerConfigurationException) {
			$this->logger->debug('Can not lookup user, no lookup server registered');
			return '';
		} catch (\InvalidArgumentException) {
			// Nothing to do, assuming we have not found anything
		}

		return $location;
	}

	/**
	 * @throws LookupServerConfigurationException if no lookup server is configured
	 * @throws \Exception if the lookup server request fails or returns an invalid response
	 */
	public function isEmailKnown(string $email): bool {
		$body = $this->queryLookupServer($email, ['email']);
		if (!is_array($body)) {
			throw new \UnexpectedValueException('invalid response from lookup server');
		}

		return ($body['federationId'] ?? '') !== '';
	}

	/**
	 * query lookup server and return result
	 *
	 * @throws LookupServerConfigurationException
	 * @throws \Exception
	 */
	protected function queryLookupServer(string $search, array $matchKeys = []): mixed {
		$this->logger->debug('queryLookupServer: asking lookup server for: ' . $search . ' (matchKeys: ' . json_encode($matchKeys) . ')');
		$client = $this->clientService->newClient();
		$response = $client->get(
			$this->gss->getLookupServerUrl() . '/users',
			$this->configureClient(
				[
					'query' => [
						'search' => urlencode($search),
						'exact' => '1',
						'keys' => $matchKeys
					]
				]
			)
		);

		return json_decode($response->getBody(), true);
	}

	public function getUserLocation(string $address, string &$uid = ''): string {
		try {
			return match ($this->config->getSystemValueString('gss.username_format', 'validate')) {
				'ignore' => $this->getUserLocation_Ignore($address),
				'sanitize' => $this->getUserLocation_Sanitize($address, $uid),
				'', 'validate' => $this->getUserLocation_Validate($address)
			};
		} catch (\UnhandledMatchError) {
			throw new \UnhandledMatchError('gss.username_format in config.php is not valid');
		}
	}

	private function getUserLocation_Validate(string $address): string {
		try {
			$cloudId = $this->cloudIdManager->resolveCloudId($address);
			$location = $cloudId->getRemote();

			return rtrim($location, '/');
		} catch (\InvalidArgumentException) {
			$this->logger->notice('(CloudIdManager) Invalid Federated Cloud ID ' . $address);
			throw new \InvalidArgumentException('Invalid Federated Cloud ID');
		}
	}

	private function getUserLocation_Ignore(string $address, ?string &$uid = ''): string {
		$atPos = strrpos($address, '@');
		if (!$atPos) {
			$this->logger->notice('(Local) Invalid Federated Cloud ID ' . $address);
			throw new \InvalidArgumentException('Invalid Federated Cloud ID');
		}

		$uid = substr($address, 0, $atPos);
		$url = substr($address, $atPos + 1);
		$url = (str_starts_with($url, 'https://')) ? substr($url, 8) : $url;
		$url = (str_starts_with($url, 'http://')) ? substr($url, 7) : $url;

		return rtrim($url, '/');
	}

	/**
	 * based on the sanitizeUsername() method from apps/user_ldap/lib/Access.php
	 *
	 *
	 */
	private function getUserLocation_Sanitize(string $address, string &$uid): string {
		$address = $this->getUserLocation_Ignore($address, $extractedUid);
		$this->sanitizeUid($extractedUid);
		$uid = $extractedUid;

		return $address;
	}

	/**
	 * get addresses of each instance of the global scale from lus
	 *
	 * @return string[]
	 */
	public function getInstances(): array {
		$client = $this->clientService->newClient();
		try {
			$response = $client->get($this->gss->getLookupServerUrl() . '/gs/instances', $this->configureClient(['body' => json_encode(['authKey' => $this->gss->getJwtKey()])]));
		} catch (LookupServerConfigurationException $e) {
			return [];
		}

		try {
			return json_decode($response->getBody(), true, flags: JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			return [];
		}
	}

	public function sanitizeUid(string &$uid = ''): void {
		if ($this->config->getSystemValueString('gss.username_format', '') !== 'sanitize') {
			return;
		}

		$uid = htmlentities($uid, ENT_NOQUOTES, 'UTF-8');

		$uid = preg_replace(
			'#&([A-Za-z])(?:acute|cedil|caron|circ|grave|orn|ring|slash|th|tilde|uml);#', '\1', $uid
		);
		$uid = preg_replace('#&([A-Za-z]{2})(?:lig);#', '\1', (string)$uid);
		$uid = preg_replace('#&[^;]+;#', '', (string)$uid);
		$uid = str_replace(' ', '_', $uid);
		$uid = preg_replace('/[^a-zA-Z0-9_.@-]/u', '', $uid);

		if (strlen((string)$uid) > 64) {
			$uid = hash('sha256', (string)$uid, false);
		}

		if ($uid === '') {
			throw new \InvalidArgumentException(
				'provided name template for username does not contain any allowed characters'
			);
		}
	}

	public function configureClient(array $options): array {
		return array_merge(
			[
				'verify' => !$this->config->getSystemValueBool('gss.selfsigned.allow', false),
				'timeout' => 10,
				'connect_timeout' => 3,
			],
			$options
		);
	}
}
