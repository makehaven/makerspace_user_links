<?php

declare(strict_types=1);

namespace Drupal\makerspace_user_links\AssignedActivities;

use Drupal\Core\Url;
use Civi\Api4\Contact;
use Civi\Api4\Activity;
use Civi\Api4\ActivityContact;
use Civi\Api4\Contribution;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Open CiviCRM activities assigned to a staff contact.
 *
 * "Open" is CiviCRM's own incomplete status class (Scheduled, Left Message,
 * ...). It is what separates real to-dos from the thousands of records filed
 * under a staff member's name: filed inbound emails and Calendly tours are
 * written already Completed (Kate, 2026-10-22: 4,918 assigned, none open).
 */
class AssignedActivities {

  public function __construct(
    protected ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * Whether CiviCRM is installed and booted for this request.
   */
  public function available(): bool {
    if (!$this->moduleHandler->moduleExists('civicrm') || !\Drupal::hasService('civicrm')) {
      return FALSE;
    }
    try {
      \Drupal::service('civicrm')->initialize();
      return TRUE;
    }
    catch (\Throwable $e) {
      return FALSE;
    }
  }

  /**
   * The CiviCRM contact of a Drupal account, or NULL.
   */
  public function contactId(AccountInterface $account): ?int {
    if ($account->isAnonymous() || !$this->available()) {
      return NULL;
    }
    $id = \CRM_Core_BAO_UFMatch::getContactId($account->id());
    return $id ? (int) $id : NULL;
  }

  /**
   * Status values CiviCRM counts as not done.
   *
   * @return int[]
   *   Activity status values.
   */
  public function openStatuses(): array {
    return array_map('intval', array_keys(\CRM_Activity_BAO_Activity::getStatusesByType(\CRM_Activity_BAO_Activity::INCOMPLETE)));
  }

  /**
   * Open activities assigned to a contact, soonest first.
   *
   * @param int $contactId
   *   The assignee.
   * @param int[]|null $ids
   *   Limit to these activities (the notifier's just-assigned set).
   * @param int $limit
   *   Maximum rows.
   *
   * @return array[]
   *   Rows with id, subject, details, type, type_id, date, overdue, targets
   *   (names), source (name), status, target_id, url (CiviCRM) and list_url
   *   (the task's card on /assigned-to-me).
   */
  public function open(int $contactId, ?array $ids = NULL, int $limit = 200): array {
    $get = Activity::get(FALSE)
      ->addSelect('id', 'subject', 'details', 'activity_date_time', 'activity_type_id', 'activity_type_id:label', 'activity_type_id:name', 'status_id:label', 'source_record_id')
      ->addWhere('assignee_contact_id', 'CONTAINS', $contactId)
      ->addWhere('status_id', 'IN', $this->openStatuses())
      ->addWhere('is_deleted', '=', FALSE)
      ->addWhere('is_current_revision', '=', TRUE)
      ->addOrderBy('activity_date_time', 'ASC')
      ->setLimit($limit);
    if ($ids !== NULL) {
      if (!$ids) {
        return [];
      }
      $get->addWhere('id', 'IN', array_values($ids));
    }
    $activities = (array) $get->execute()->indexBy('id');
    if (!$activities) {
      return [];
    }

    // Who each activity is with, and who filed it.
    $people = [];
    $links = ActivityContact::get(FALSE)
      ->addSelect('activity_id', 'contact_id', 'contact_id.display_name', 'record_type_id:name')
      ->addWhere('activity_id', 'IN', array_keys($activities))
      ->addWhere('record_type_id:name', 'IN', ['Activity Targets', 'Activity Source'])
      ->execute();
    foreach ($links as $link) {
      $role = $link['record_type_id:name'] === 'Activity Source' ? 'source' : 'targets';
      $people[$link['activity_id']][$role][(int) $link['contact_id']] = (string) $link['contact_id.display_name'];
    }

    $now = \Drupal::time()->getRequestTime();
    $rows = [];
    foreach ($activities as $id => $activity) {
      $targets = $people[$id]['targets'] ?? [];
      $source = $people[$id]['source'] ?? [];
      $date = (string) ($activity['activity_date_time'] ?? '');
      $cid = array_key_first($targets) ?? array_key_first($source);
      $rows[] = [
        'id' => (int) $id,
        'subject' => trim((string) ($activity['subject'] ?? '')),
        'details' => (string) ($activity['details'] ?? ''),
        'type' => (string) ($activity['activity_type_id:label'] ?? ''),
        'type_id' => (int) ($activity['activity_type_id'] ?? 0),
        'date' => $date,
        'overdue' => $date !== '' && strtotime($date) < $now,
        'targets' => array_values($targets),
        'source' => (string) (reset($source) ?: ''),
        'status' => (string) ($activity['status_id:label'] ?? ''),
        'type_name' => (string) ($activity['activity_type_id:name'] ?? ''),
        'source_record_id' => (int) ($activity['source_record_id'] ?? 0),
        'target_id' => $cid ? (int) $cid : NULL,
        'list_url' => self::listUrl((int) $id),
        'url' => $this->url((int) $id, $cid),
      ];
    }
    return $rows;
  }

  /**
   * Open and overdue counts for a contact.
   *
   * @return int[]
   *   ['open' => n, 'overdue' => n].
   */
  public function counts(int $contactId): array {
    $base = fn() => Activity::get(FALSE)
      ->selectRowCount()
      ->addWhere('assignee_contact_id', 'CONTAINS', $contactId)
      ->addWhere('status_id', 'IN', $this->openStatuses())
      ->addWhere('is_deleted', '=', FALSE)
      ->addWhere('is_current_revision', '=', TRUE);
    return [
      'open' => $base()->execute()->countMatched(),
      'overdue' => $base()->addWhere('activity_date_time', '<', date('Y-m-d H:i:s', \Drupal::time()->getRequestTime()))->execute()->countMatched(),
    ];
  }

  /**
   * Email, phone, mailing address and privacy flags, for the task card.
   *
   * @return array
   *   Keys email, phone, address (lines), flags (labels).
   */
  public function contactCard(int $contactId): array {
    $contact = Contact::get(FALSE)
      ->addSelect(
        'do_not_mail',
        'do_not_email',
        'email_primary.email',
        'phone_primary.phone',
        'address_primary.street_address',
        'address_primary.supplemental_address_1',
        'address_primary.supplemental_address_2',
        'address_primary.city',
        'address_primary.state_province_id:abbr',
        'address_primary.postal_code',
      )
      ->addWhere('id', '=', $contactId)
      ->execute()
      ->first() ?? [];
    $address = [];
    foreach (['street_address', 'supplemental_address_1', 'supplemental_address_2', 'city', 'postal_code'] as $key) {
      $address[$key] = $contact['address_primary.' . $key] ?? '';
    }
    $address['state'] = $contact['address_primary.state_province_id:abbr'] ?? '';
    return [
      'email' => trim((string) ($contact['email_primary.email'] ?? '')),
      'phone' => trim((string) ($contact['phone_primary.phone'] ?? '')),
      'address' => TaskActions::addressLines($address),
      'flags' => TaskActions::contactFlags($contact),
    ];
  }

  /**
   * Whether an open activity is assigned to a contact.
   */
  public function isAssignedTo(int $activityId, int $contactId): bool {
    return Activity::get(FALSE)
      ->selectRowCount()
      ->addWhere('id', '=', $activityId)
      ->addWhere('assignee_contact_id', 'CONTAINS', $contactId)
      ->addWhere('is_deleted', '=', FALSE)
      ->execute()
      ->countMatched() > 0;
  }

  /**
   * Applies a one-click action and optional note to an activity.
   *
   * Finishing a gift task dates it today, and finishing a donor's thank-you
   * also fills in the gift's Thank You date when it is empty.
   *
   * @param int $activityId
   *   The activity; the caller has checked it is assigned to the actor.
   * @param string $action
   *   A key of TaskActions::actions().
   * @param string $note
   *   Plain-text note, may be empty.
   * @param string $actor
   *   Name to sign the note with.
   *
   * @return bool
   *   TRUE when the task left the open list.
   */
  public function act(int $activityId, string $action, string $note, string $actor): bool {
    $spec = TaskActions::actions()[$action] ?? NULL;
    if ($spec === NULL) {
      throw new \InvalidArgumentException('Unknown action ' . $action);
    }
    $now = \Drupal::time()->getRequestTime();
    $current = Activity::get(FALSE)
      ->addSelect('details', 'activity_type_id:name', 'source_record_id')
      ->addWhere('id', '=', $activityId)
      ->execute()
      ->first();
    $type = (string) ($current['activity_type_id:name'] ?? '');
    $gift = (int) ($current['source_record_id'] ?? 0);
    $details = (string) ($current['details'] ?? '');
    $details = TaskActions::appendNote($details, TaskActions::historyLine($action, $note), $actor, $now);

    $update = Activity::update(FALSE)
      ->addWhere('id', '=', $activityId)
      ->addValue('details', $details);
    if ($spec['status'] !== NULL) {
      $update->addValue('status_id:name', $spec['status']);
    }
    if ($action === 'snooze') {
      $update->addValue('activity_date_time', TaskActions::snoozeDate($now));
    }
    elseif (TaskActions::datedWhenDone($action, $type)) {
      $update->addValue('activity_date_time', date('Y-m-d H:i:s', $now));
    }
    $update->execute();
    if (TaskActions::thanksDonor($action, $type, $gift)) {
      // Never overwrites a date staff entered.
      Contribution::update(FALSE)
        ->addWhere('id', '=', $gift)
        ->addWhere('thankyou_date', 'IS NULL')
        ->addValue('thankyou_date', date('Y-m-d H:i:s', $now))
        ->execute();
    }
    return (bool) $spec['closes'];
  }

  /**
   * Absolute link to a task's card on /assigned-to-me.
   */
  public static function listUrl(int $activityId): string {
    $options = ['absolute' => TRUE, 'fragment' => 'task-' . $activityId];
    return Url::fromRoute('makerspace_user_links.assigned_to_me', [], $options)->toString();
  }

  /**
   * Absolute link to an activity in CiviCRM.
   */
  public function url(int $activityId, ?int $contactId = NULL): string {
    $query = 'action=view&reset=1&id=' . $activityId . ($contactId ? '&cid=' . $contactId : '');
    return \CRM_Utils_System::url('civicrm/activity', $query, TRUE, NULL, FALSE);
  }

}
