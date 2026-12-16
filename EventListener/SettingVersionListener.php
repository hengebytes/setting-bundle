<?php

namespace Hengebytes\SettingBundle\EventListener;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Hengebytes\SettingBundle\Handler\SettingHandler;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
class SettingVersionListener
{
    private bool $hasChangedSettings = false;

    public function __construct(
        #[Autowire(param: 'hengebytes.entity.setting.class')] private readonly string $entityClass,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $uow = $args->getObjectManager()->getUnitOfWork();
        $entities = [
            ...$uow->getScheduledEntityInsertions(),
            ...$uow->getScheduledEntityUpdates(),
            ...$uow->getScheduledEntityDeletions(),
        ];
        foreach ($entities as $entity) {
            if ($entity instanceof $this->entityClass) {
                $this->hasChangedSettings = true;

                return;
            }
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        if ($this->hasChangedSettings) {
            $this->hasChangedSettings = false;
            $this->changeVersion($args->getObjectManager());
        }
    }

    private function changeVersion(EntityManagerInterface $em): void
    {
        $version = bin2hex(random_bytes(8));
        $updated = $em
            ->createQuery(sprintf('UPDATE %s s SET s.value = :value WHERE s.name = :name', $this->entityClass))
            ->setParameter('value', $version)
            ->setParameter('name', SettingHandler::VERSION_SETTING)
            ->execute();
        if ($updated > 0) {
            return;
        }

        $metadata = $em->getClassMetadata($this->entityClass);
        try {
            $em->getConnection()->insert($metadata->getTableName(), [
                $metadata->getColumnName('name') => SettingHandler::VERSION_SETTING,
                $metadata->getColumnName('value') => $version,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Created meanwhile by another change
            $this->changeVersion($em);
        }
    }
}
