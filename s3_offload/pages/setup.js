const backupToggle = document.getElementById('backup_enabled');
const backupFields = document.getElementById('backup_fields');
if (backupToggle && backupFields) {
    const updateBackupFields = () => {
        backupFields.hidden = !backupToggle.checked;
    };
    backupToggle.addEventListener('change', updateBackupFields);
    updateBackupFields();
}
