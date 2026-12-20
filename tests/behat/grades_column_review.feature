@quizaccess @quizaccess_tagproctoring @javascript
Feature: Grades page shows the proctoring verdict only after review
  In order not to act on a wrong automatic verdict
  As a teacher
  I need the Grades page to show the proctoring verdict only for attempts a person has reviewed

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Terry     | Teacher  | teacher1@example.com |
      | student1 | Sam       | One      | student1@example.com |
      | student2 | Sue       | Two      | student2@example.com |
      | student3 | Sid       | Three    | student3@example.com |
    And the following "courses" exist:
      | fullname | shortname |
      | Course 1 | C1        |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
      | student2 | C1     | student        |
      | student3 | C1     | student        |
    And the following "question categories" exist:
      | contextlevel | reference | name           |
      | Course       | C1        | Test questions |
    And the following "questions" exist:
      | questioncategory | qtype     | name | questiontext   |
      | Test questions   | truefalse | TF1  | First question |
    And the following "activities" exist:
      | activity | name   | course | tagproctoring_enabled |
      | quiz     | Quiz 1 | C1     | 1                     |
    And quiz "Quiz 1" contains the following questions:
      | question | page |
      | TF1      | 1    |
    And user "student1" has attempted "Quiz 1" with responses:
      | slot | response |
      | 1    | True     |
    And user "student2" has attempted "Quiz 1" with responses:
      | slot | response |
      | 1    | True     |
    And user "student3" has attempted "Quiz 1" with responses:
      | slot | response |
      | 1    | True     |

  Scenario: Only reviewed attempts show a verdict; the others show "Not reviewed yet"
    Given the proctoring monitor logged "multiplefaces" for "student1" on "Quiz 1"
    And the proctoring monitor logged "multiplefaces" for "student2" on "Quiz 1"
    And the proctoring monitor logged "screenshare" for "student3" on "Quiz 1"
    And the proctoring attempt of "student2" on "Quiz 1" is marked as reviewed
    And the proctoring attempt of "student3" on "Quiz 1" is marked as reviewed and valid
    When I am on the "Quiz 1" "mod_quiz > Grades report" page logged in as "teacher1"
    Then "Not reviewed yet" "text" should exist in the "Sam One" "table_row"
    And "Needs Review" "text" should not exist in the "Sam One" "table_row"
    And "Needs Review" "text" should exist in the "Sue Two" "table_row"
    And "Valid" "text" should exist in the "Sid Three" "table_row"
    And "Not reviewed yet" "text" should not exist in the "Sid Three" "table_row"
