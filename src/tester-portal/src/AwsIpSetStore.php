<?php

declare(strict_types=1);

namespace WorkBC\TesterPortal;

use Aws\Exception\AwsException;
use Aws\WAFV2\WAFV2Client;

/**
 * AWS WAFv2 IP sets. Credentials come from the SDK's default chain: in EKS that is the pod's
 * service-account role (IRSA); locally, the usual AWS_* variables or profile.
 */
final class AwsIpSetStore implements IpSetStore
{
    private ?WAFV2Client $client = null;

    public function __construct(private readonly string $scope, private readonly string $region, private readonly int $timeout)
    {
    }

    public function get(string $name, string $id): array
    {
        $result = $this->client()->getIPSet(['Name' => $name, 'Id' => $id, 'Scope' => $this->scope]);

        return [
            'addresses' => array_values((array) ($result['IPSet']['Addresses'] ?? [])),
            'lockToken' => (string) $result['LockToken'],
            'description' => (string) ($result['IPSet']['Description'] ?? ''),
        ];
    }

    public function update(string $name, string $id, array $addresses, string $lockToken, string $description): void
    {
        $params = ['Name' => $name, 'Id' => $id, 'Scope' => $this->scope, 'Addresses' => $addresses, 'LockToken' => $lockToken];
        // UpdateIPSet replaces the description too; leaving it out would blank the existing one.
        if ($description !== '') {
            $params['Description'] = $description;
        }
        try {
            $this->client()->updateIPSet($params);
        } catch (AwsException $e) {
            if ($e->getAwsErrorCode() === 'WAFOptimisticLockException') {
                throw new LockConflictException($e->getMessage(), 0, $e);
            }
            throw $e;
        }
    }

    private function client(): WAFV2Client
    {
        return $this->client ??= new WAFV2Client([
            'version' => '2019-07-29',
            'region' => $this->region,
            'http' => ['timeout' => $this->timeout, 'connect_timeout' => 5],
        ]);
    }
}
