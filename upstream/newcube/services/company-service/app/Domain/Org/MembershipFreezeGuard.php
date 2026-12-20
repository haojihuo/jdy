<?php

namespace App\Domain\Org;

use App\Models\Tenant\IamUser;
use InvalidArgumentException;

/**
 * Reject a new grant when any iam user is frozen in user_companies.
 * Status is read from users-service for this company. The client payload is not trusted.
 */
class MembershipFreezeGuard
{
    public function __construct(private readonly UsersServiceClient $users) {}

    /**
     * @param  list<int>  $iamUserIds
     */
    public function assertNoneFrozen(int $companyId, array $iamUserIds): void
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($id) => (int) $id, $iamUserIds),
            static fn (int $id) => $id > 0
        )));
        if ($ids === []) {
            return;
        }

        $iamUsers = IamUser::query()
            ->where('company_id', $companyId)
            ->whereIn('id', $ids)
            ->get()
            ->keyBy(static fn (IamUser $iam) => (int) $iam->id);

        $platformUserIds = [];
        foreach ($ids as $iamUserId) {
            /** @var IamUser|null $iam */
            $iam = $iamUsers->get($iamUserId);
            $platformUserId = $iam !== null ? (int) $iam->user_id : 0;
            if ($platformUserId <= 0) {
                throw new InvalidArgumentException(
                    "\u{65E0}\u{6CD5}\u{786E}\u{8BA4}\u{6210}\u{5458}\u{72B6}\u{6001}\u{FF0C}\u{8BF7}\u{7A0D}\u{540E}\u{91CD}\u{8BD5}"
                );
            }
            $platformUserIds[$iamUserId] = $platformUserId;
        }

        $profiles = $this->users->batchProfiles(array_values($platformUserIds), $companyId);

        foreach ($platformUserIds as $platformUserId) {
            $profile = $profiles[$platformUserId] ?? null;
            $status = is_array($profile) ? ($profile['member_status'] ?? null) : null;
            if ($status === 'frozen') {
                throw new InvalidArgumentException(
                    "\u{6210}\u{5458}\u{5DF2}\u{51BB}\u{7ED3}\u{FF0C}\u{4E0D}\u{80FD}\u{6388}\u{4E88}\u{6743}\u{9650}"
                );
            }
            if (! is_string($status) || $status === '') {
                throw new InvalidArgumentException(
                    "\u{65E0}\u{6CD5}\u{786E}\u{8BA4}\u{6210}\u{5458}\u{72B6}\u{6001}\u{FF0C}\u{8BF7}\u{7A0D}\u{540E}\u{91CD}\u{8BD5}"
                );
            }
        }
    }
}
