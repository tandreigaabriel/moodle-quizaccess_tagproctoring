@quizaccess @quizaccess_tagproctoring
Feature: Practice exam without keeping videos and photos
  In order to let students get used to proctoring without filling the storage
  As a teacher
  I need a practice exam where the full check runs but no video or photo is kept

  Background:
    Given the following config values are set as admin:
      | license_token | {"expires_at":4102444800} | quizaccess_tagproctoring |
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Terry     | Teacher  | teacher1@example.com |
      | student1 | Sam       | Student  | student1@example.com |
    And the following "courses" exist:
      | fullname | shortname |
      | Course 1 | C1        |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |

  Scenario: A teacher turns a proctored quiz into a practice exam and the student is told
    Given the following "activities" exist:
      | activity | name      | course | tagproctoring_enabled |
      | quiz     | Mock exam | C1     | 1                     |
    And I am on the "Mock exam" "quiz activity editing" page logged in as "teacher1"
    When I set the following fields to these values:
      | Practice exam (do not keep videos and photos) | 1 |
    And I press "Save and display"
    Then I should see "This is a practice exam to help you get familiar with the proctoring steps before your real exam. Your videos and photos are not saved."
    And I log out
    And I am on the "Mock exam" "quiz activity" page logged in as "student1"
    And I should see "This is a practice exam to help you get familiar with the proctoring steps before your real exam. Your videos and photos are not saved."

  Scenario: The proctoring report of a practice exam says that no media is kept
    Given the following "activities" exist:
      | activity | name      | course | tagproctoring_enabled | tagproctoring_practicemode |
      | quiz     | Mock exam | C1     | 1                     | 1                          |
    And I am on the "Mock exam" "quiz activity" page logged in as "teacher1"
    When I follow "Proctoring Report"
    Then I should see "This is a practice exam: room scan videos, selfies, ID photos and screenshots are not kept, and no alert emails are sent."

  Scenario: A normal proctored exam is not a practice exam
    Given the following "activities" exist:
      | activity | name   | course | tagproctoring_enabled |
      | quiz     | Exam 1 | C1     | 1                     |
    When I am on the "Exam 1" "quiz activity" page logged in as "student1"
    Then I should not see "Practice exam"
