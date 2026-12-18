Feature: Verifikasi dan Kelola Status Tenaga Medis oleh Admin RS
  In order to make sure only legitimate medical staff can use the system
  As a hospital admin
  I want to approve, reject, deactivate, and reactivate medical staff accounts

  Background:
    Given I am logged in as the admin of "RS Universitas Airlangga (RSUA)"

  Scenario: Approve a Pending Registration
    Given a doctor "dr. Uji Coba, Sp.PD" registered at my hospital with status "pending"
    When I open the "Verifikasi Pendaftaran" page
    And I press "Setujui" for "dr. Uji Coba, Sp.PD" and confirm
    Then I should see the message "Selamat! Akun dr. Uji Coba, Sp.PD (dokter) berhasil diverifikasi dan disetujui."
    And the account status should be "active"
    And an audit log "approve_staff" should be recorded

  Scenario: Reject a Registration With a Reason
    Given a nurse "Ners Uji" registered at my hospital with status "pending"
    When I press "Tolak" for "Ners Uji"
    And I fill in the reason with "Nomor SIPP tidak dapat diverifikasi"
    And I confirm the rejection
    Then I should see the message "Permohonan pendaftaran Ners Uji telah ditolak dengan alasan yang tercatat."
    And when "Ners Uji" logs in, the rejection page should show "Nomor SIPP tidak dapat diverifikasi"

  Scenario: Failed Rejection Without a Reason
    Given a nurse "Ners Uji" registered at my hospital with status "pending"
    When I press "Tolak" for "Ners Uji" with an empty reason
    Then I should see the message "Alasan penolakan pendaftaran wajib diisi."
    And the account status should remain "pending"

  Scenario: Deactivate and Reactivate a Medical Staff
    Given an active doctor "dr. Rina Anggraini, Sp.PD" at my hospital
    When I press "Nonaktifkan" for "dr. Rina Anggraini, Sp.PD" with the reason "Cuti panjang"
    Then I should see the message "Akun tenaga medis dr. Rina Anggraini, Sp.PD berhasil dinonaktifkan."
    When I press "Aktifkan" for "dr. Rina Anggraini, Sp.PD"
    Then I should see the message "Akun tenaga medis dr. Rina Anggraini, Sp.PD berhasil diaktifkan kembali."

  Scenario: Admin Cannot Manage Staff From Another Hospital
    Given a pending doctor registered at "RSUD Dr. Soetomo"
    When I try to approve that doctor
    Then I should receive a "403 Forbidden" response

  Scenario: Failed Deactivation Without a Reason
    Given an active nurse "Ners Aktif" at my hospital
    When I press "Nonaktifkan" for "Ners Aktif" with an empty reason
    Then I should see the message "Alasan penonaktifan wajib diisi."
    And the account status should remain active
