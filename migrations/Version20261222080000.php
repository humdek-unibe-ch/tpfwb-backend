<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * No style default is a visitor text (review round 2 of task `2026-12-21-pre-release-cleanup`).
 *
 * A style default has no language, so a text default was drawn in English for every visitor and hid the
 * client's own system text. A translatable field an editor left empty now arrives empty (`null`) and the
 * client draws its system text in the visitor's language, as the list labels do since the same task.
 * Written by hand: only rows change, no schema.
 */
final class Version20261222080000 extends AbstractMigration
{
    /** @var array<string, array<string, string>> style => field => the English default that goes */
    private const DEFAULTS = [
        'login' => [
            'label_register' => 'Create account',
            'alert_rate_limited' => 'Too many failed attempts. Please try again in {minutes} min.',
        ],
        'button' => [
            'confirmation_continue' => 'OK',
            'confirmation_message' => 'Do you want to continue?',
        ],
        'reset-password' => [
            'reset_title' => 'Set a new password',
            'reset_label_pw' => 'New password',
            'reset_pw_placeholder' => 'Choose a new password',
            'reset_label_pw_confirm' => 'Confirm new password',
            'reset_pw_confirm_placeholder' => 'Repeat your new password',
            'reset_label_submit' => 'Set new password',
            'reset_success_title' => 'Password updated',
            'reset_alert_success' => 'Your password has been reset.',
            'reset_redirect_text' => 'Redirecting to sign in in {seconds}s...',
            'reset_error_invalid_token' => 'This reset link is invalid or has expired. Please request a new one.',
            'reset_error_pw_short' => 'Your new password must be at least 8 characters long.',
            'reset_error_pw_mismatch' => 'The two passwords do not match.',
            'alert_rate_limited' => 'Too many reset requests. Please try again in {minutes} min.',
        ],
        'register' => [
            'label_code' => 'Validation Code',
            'code_placeholder' => 'Enter your code',
            'label_go_home' => 'Go Home',
            'label_go_to_login' => 'Go to Login',
        ],
        'version' => [
            'title' => 'About this platform',
            'label_frameworks' => 'Frameworks',
            'label_plugins' => 'Plugins',
            'label_libraries' => 'Libraries',
            'label_web' => 'Website',
            'label_app' => 'Mobile app',
            'label_filter' => 'Filter',
            'label_no_match' => 'Nothing matches the filter.',
        ],
        'two-factor-auth' => [
            'alert_fail' => 'Invalid verification code. Please try again.',
            'title' => 'Two-Factor Authentication',
            'text_md' => 'Please enter the 6-digit code sent to your email',
            'label_submit' => 'Verify',
            'label_expiration_2fa' => 'Code expires in',
            'label_code' => 'Code',
            'alert_rate_limited' => 'Too many failed attempts. Please try again in {minutes} min.',
        ],
        'color-input' => [
            'placeholder' => 'Pick a color',
        ],
        'color-picker' => [
            'color_picker_saturation_label' => 'Saturation',
            'color_picker_hue_label' => 'Hue',
            'color_picker_alpha_label' => 'Alpha',
        ],
        'file-input' => [
            'placeholder' => 'Select files',
        ],
        'number-input' => [
            'placeholder' => 'Enter number',
        ],
        'switch' => [
            'switch_on_label' => 'On',
            'switch_off_label' => 'Off',
        ],
        'combobox' => [
            'placeholder' => 'Select option',
        ],
        'avatar' => [
            'alt' => 'Avatar',
        ],
        'spoiler' => [
            'spoiler_show_label' => 'Show more',
            'spoiler_hide_label' => 'Hide',
        ],
        'highlight' => [
            'text' => 'Highlight some text in this content',
            'highlight_highlight' => 'highlight',
        ],
        'select' => [
            'placeholder' => 'Select an option',
        ],
        'rich-text-editor' => [
            'rich_text_editor_placeholder' => 'Start writing...',
        ],
        'form-log' => [
            'btn_save_label' => 'Save',
            'btn_cancel_label' => 'Cancel',
            'alert_error' => 'An error occurred while submitting the form',
            'alert_success_title' => 'Success',
            'alert_error_title' => 'Error',
            'confirm_message' => 'Are you sure you want to submit?',
        ],
        'form-record' => [
            'btn_save_label' => 'Save',
            'btn_update_label' => 'Update',
            'btn_cancel_label' => 'Cancel',
            'alert_error' => 'An error occurred while saving the record',
            'alert_success_title' => 'Success',
            'alert_error_title' => 'Error',
            'confirm_message' => 'Are you sure you want to submit?',
        ],
        'profile' => [
            'profile_title' => 'My Profile',
            'profile_label_email' => 'Email',
            'profile_label_username' => 'Username',
            'profile_label_name' => 'Full Name',
            'profile_label_created' => 'Account Created',
            'profile_label_last_login' => 'Last Login',
            'profile_label_timezone' => 'Timezone',
            'profile_account_info_title' => 'Account Information',
            'profile_name_change_title' => 'Change Display Name',
            'profile_name_change_description' => '<p>Update your display name. This will be visible to other users.</p>',
            'profile_name_change_label' => 'New Display Name',
            'profile_name_change_placeholder' => 'Enter new display name',
            'profile_name_change_button' => 'Update Display Name',
            'profile_name_change_success' => 'Display name updated successfully!',
            'profile_name_change_error_required' => 'Display name is required',
            'profile_name_change_error_invalid' => 'Display name contains invalid characters',
            'profile_name_change_error_general' => 'Failed to update display name. Please try again.',
            'profile_password_reset_title' => 'Change Password',
            'profile_password_reset_description' => '<p>Set a new password for your account. Make sure it is strong and secure.</p>',
            'profile_password_reset_label_current' => 'Current Password',
            'profile_password_reset_label_new' => 'New Password',
            'profile_password_reset_label_confirm' => 'Confirm New Password',
            'profile_password_reset_placeholder_current' => 'Enter current password',
            'profile_password_reset_placeholder_new' => 'Enter new password',
            'profile_password_reset_placeholder_confirm' => 'Confirm new password',
            'profile_password_reset_button' => 'Update Password',
            'profile_password_reset_success' => 'Password updated successfully!',
            'profile_password_reset_error_current_required' => 'Current password is required',
            'profile_password_reset_error_current_wrong' => 'Current password is incorrect',
            'profile_password_reset_error_new_required' => 'New password is required',
            'profile_password_reset_error_confirm_required' => 'Password confirmation is required',
            'profile_password_reset_error_mismatch' => 'New passwords do not match',
            'profile_password_reset_error_weak' => 'Password is too weak. Please choose a stronger password.',
            'profile_password_reset_error_general' => 'Failed to update password. Please try again.',
            'profile_delete_title' => 'Delete Account',
            'profile_delete_description' => '<p>Permanently delete your account and all associated data. This action cannot be undone.</p>',
            'profile_delete_alert_text' => 'This action cannot be undone. All your data will be permanently deleted.',
            'profile_delete_modal_warning' => '<p>Deleting your account will permanently remove all your data, including profile information, preferences, and any content you have created.</p>',
            'profile_delete_label_email' => 'Confirm Email',
            'profile_delete_placeholder_email' => 'Enter your email to confirm',
            'profile_delete_button' => 'Delete Account',
            'profile_delete_success' => 'Account deleted successfully.',
            'profile_delete_error_email_required' => 'Email confirmation is required',
            'profile_delete_error_email_mismatch' => 'Email does not match your account email',
            'profile_delete_error_general' => 'Failed to delete account. Please try again.',
            'profile_communication_preferences_title' => 'Communication Preferences',
            'profile_communication_preferences_description' => '<p>Choose which messages TPF Workbench may send you. Account and security messages are always delivered.</p>',
            'profile_receive_notifications_label' => 'Receive notifications',
            'profile_receive_notifications_description' => 'Allow scheduled push notifications from TPF Workbench.',
            'profile_receive_emails_label' => 'Receive emails',
            'profile_receive_emails_description' => 'Allow scheduled (non-essential) emails from TPF Workbench.',
            'profile_communication_preferences_button' => 'Update Preferences',
            'profile_communication_preferences_success' => 'Communication preferences updated successfully!',
            'profile_communication_preferences_error_general' => 'Failed to update communication preferences. Please try again.',
            'profile_timezone_change_title' => 'Change Timezone',
            'profile_timezone_change_description' => '<p>Select your preferred timezone. This will affect how dates and times are displayed.</p>',
            'profile_timezone_change_label' => 'Timezone',
            'profile_timezone_change_placeholder' => 'Select a timezone',
            'profile_timezone_change_button' => 'Update Timezone',
            'profile_timezone_change_success' => 'Timezone updated successfully!',
            'profile_timezone_change_error_required' => 'Timezone is required',
            'profile_timezone_change_error_general' => 'Failed to update timezone. Please try again.',
            'activity_share_label' => 'Share my activity with the study team',
            'activity_share_description' => 'Which pages you open and how long you stay. You can change this at any time.',
            'label_logout' => 'Log out',
        ],
        'validate' => [
            'label_pw' => 'Password',
            'alert_fail' => 'Validation failed. Please check your information and try again.',
            'label_pw_confirm' => 'Confirm Password',
            'title' => 'Account Validation',
            'subtitle' => 'Please complete your account setup to activate your account',
            'alert_success' => 'Account validated successfully! Welcome to our platform.',
            'label_name' => 'Name',
            'name_placeholder' => 'Enter your full name',
            'label_activate' => 'Activate Account',
            'pw_placeholder' => 'Enter your password',
            'label_cancel' => 'Cancel',
            'anonymous_user_name_description' => 'This name will be visible to other users',
            'label_timezone' => 'Timezone',
            'label_save' => 'Save',
            'label_update' => 'Update',
            'loading_title' => 'Validating Link',
            'loading_text' => 'Please wait while we validate your account activation link...',
            'error_title' => 'Invalid Validation Link',
            'error_heading' => 'Account validation failed',
            'error_text' => 'This validation link is invalid or has expired. Please request a new validation email.',
            'success_title' => 'Success',
            'redirect_text' => 'Redirecting to login in {seconds}s...',
        ],
        'not-found' => [
            'message' => 'The page you are looking for does not exist or has been moved.',
            'button_label' => 'Back to home',
            'login_label' => 'Sign in',
        ],
        'entry-form-list' => [
            'btn_save_label' => 'Save',
            'btn_update_label' => 'Update',
            'btn_cancel_label' => 'Cancel',
            'alert_error' => 'An error occurred while saving the record',
            'alert_success_title' => 'Success',
            'alert_error_title' => 'Error',
            'confirm_message' => 'Are you sure you want to submit?',
        ],
    ];

    public function getDescription(): string
    {
        return 'Style defaults of translatable text fields leave: the client draws its system text';
    }

    public function up(Schema $schema): void
    {
        foreach (self::DEFAULTS as $style => $fields) {
            foreach ($fields as $field => $default) {
                $this->setDefault($style, $field, null);
            }
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::DEFAULTS as $style => $fields) {
            foreach ($fields as $field => $default) {
                $this->setDefault($style, $field, $default);
            }
        }
    }

    private function setDefault(string $style, string $field, ?string $default): void
    {
        $this->addSql(
            'UPDATE rel_fields_styles rfs '
            . 'INNER JOIN styles s ON s.id = rfs.id_styles AND s.id_plugins IS NULL '
            . 'INNER JOIN fields f ON f.id = rfs.id_fields AND f.id_plugins IS NULL '
            . 'SET rfs.default_value = ? WHERE s.name = ? AND f.name = ?',
            [$default, $style, $field],
        );
    }
}
