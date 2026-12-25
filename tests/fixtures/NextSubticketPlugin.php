<?php

declare(strict_types=1);

/**
 * Subticket Manager after release 2.1.1: refuses to link merged tickets and
 * to unlink a ticket that was merged into another one
 *
 * Put it into PluginManager::$extraActive to use it instead of the 2.1.1
 * stand-in.
 */
class NextSubticketPlugin extends SubticketPlugin
{
    public function isMergedChild($ticketId): bool
    {
        $ticket = Ticket::lookup($ticketId);

        return $ticket && $ticket->getMergeType() !== 'visual' && $ticket->getPid();
    }

    public function linkTicket($childId, $parentId)
    {
        foreach ([$childId, $parentId] as $id) {
            if (Ticket::lookup($id)->getMergeType() !== 'visual') {
                return false;
            }
        }

        return parent::linkTicket($childId, $parentId);
    }

    public function unlinkTicket($childId)
    {
        return $this->isMergedChild($childId) ? false : parent::unlinkTicket($childId);
    }
}
