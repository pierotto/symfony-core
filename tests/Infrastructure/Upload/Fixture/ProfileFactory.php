<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Upload\Fixture;

use Pierotto\SymfonyCore\Infrastructure\Upload\UploadProfile;
use Pierotto\SymfonyCore\Infrastructure\Upload\UploadsExtension;
use Symfony\Component\Config\Definition\Processor;

/**
 * Passes the configuration through its tree, so the defaults are those of an application.
 *
 * @phpstan-import-type ProfileConfig from UploadProfile
 */
final class ProfileFactory
{
    /**
     * @param array<string, mixed> $config
     */
    public static function create(array $config): UploadProfile
    {
        /** @var array{test: ProfileConfig} $profiles */
        $profiles = new Processor()->process(UploadsExtension::node()->getNode(true), [['test' => $config]]);

        return UploadProfile::fromConfig('test', $profiles['test']);
    }
}
