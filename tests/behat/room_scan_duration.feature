@quizaccess @quizaccess_tagproctoring
Feature: Room scan duration
  In order to control how long students scan their room
  As an administrator or teacher
  I need the site setting to apply to every quiz unless a quiz sets its own duration

  Background:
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
    And the following "question categories" exist:
      | contextlevel | reference | name           |
      | Course       | C1        | Test questions |
    And the following "questions" exist:
      | questioncategory | qtype     | name | questiontext    |
      | Test questions   | truefalse | TF1  | First question  |
    And the following config values are set as admin:
      | config        | value                     | plugin                   |
      | scanduration  | 30                        | quizaccess_tagproctoring |
      | license_token | {"expires_at":4102444800} | quizaccess_tagproctoring |

  Scenario: A quiz without its own duration shows and follows the site setting
    Given the following "activities" exist:
      | activity | name   | course | tagproctoring_enabled | tagproctoring_enableroomscan | tagproctoring_durationsec |
      | quiz     | Quiz 1 | C1     | 1                     | 1                            | 0                         |
    When I am on the "Quiz 1" "quiz activity editing" page logged in as "teacher1"
    Then the field "Room scan duration for this quiz (seconds)" matches value ""
    And I should see "Leave empty to use the site setting (currently 30 seconds)"

  Scenario: A teacher can only enter a quiz duration from 30 to 180 seconds
    Given the following "activities" exist:
      | activity | name   | course | tagproctoring_enabled | tagproctoring_enableroomscan | tagproctoring_durationsec |
      | quiz     | Quiz 1 | C1     | 1                     | 1                            | 0                         |
    And I am on the "Quiz 1" "quiz activity editing" page logged in as "teacher1"
    When I set the field "Room scan duration for this quiz (seconds)" to "20"
    And I press "Save and return to course"
    Then I should see "Enter a whole number of seconds from 30 to 180."
    And I set the field "Room scan duration for this quiz (seconds)" to "181"
    And I press "Save and return to course"
    And I should see "Enter a whole number of seconds from 30 to 180."
    And I set the field "Room scan duration for this quiz (seconds)" to "60"
    And I press "Save and return to course"
    And I should not see "Enter a whole number of seconds"
    And I am on the "Quiz 1" "quiz activity editing" page
    And the field "Room scan duration for this quiz (seconds)" matches value "60"

  Scenario: The site setting only accepts 30 to 180 seconds
    Given I log in as "admin"
    And I navigate to "Plugins > Activity modules > Quiz > TAG Proctoring" in site administration
    When I set the field "Room scan duration (seconds)" to "10"
    And I press "Save changes"
    Then I should see "Enter a whole number of seconds from 30 to 180."
    And I set the field "Room scan duration (seconds)" to "200"
    And I press "Save changes"
    And I should see "Enter a whole number of seconds from 30 to 180."
    And I set the field "Room scan duration (seconds)" to "60"
    And I press "Save changes"
    And I should see "Changes saved"
    And the field "Room scan duration (seconds)" matches value "60"

  @javascript
  Scenario: The student's room scan uses the site setting
    Given the following "activities" exist:
      | activity | name   | course | tagproctoring_enabled | tagproctoring_enableroomscan | tagproctoring_durationsec |
      | quiz     | Quiz 1 | C1     | 1                     | 1                            | 0                         |
    And quiz "Quiz 1" contains the following questions:
      | question | page |
      | TF1      | 1    |
    And I am on the "Quiz 1" "quiz activity" page logged in as "student1"
    When I press "Attempt quiz"
    And I accept the proctoring exam rules
    And I go straight to the proctoring room scan step
    Then I should see "Room and Desk Scan"
    And I test the room scan sound
    And the room scan voice "test" should have played
    And I click on "Start room scan" "button"
    And the room scan timer should show a total of "30" seconds
    And the room scan voice "part1" should have played
    And the room scan voice "part2" should have played

  @javascript
  Scenario: A quiz duration overrides the site setting for that quiz only
    Given the following "activities" exist:
      | activity | name   | course | tagproctoring_enabled | tagproctoring_enableroomscan | tagproctoring_durationsec |
      | quiz     | Quiz 1 | C1     | 1                     | 1                            | 60                        |
    And quiz "Quiz 1" contains the following questions:
      | question | page |
      | TF1      | 1    |
    And I am on the "Quiz 1" "quiz activity" page logged in as "student1"
    When I press "Attempt quiz"
    And I accept the proctoring exam rules
    And I go straight to the proctoring room scan step
    And I click on "Start room scan" "button"
    Then the room scan timer should show a total of "60" seconds
