# Kalendarium

This is a web application for managing and exporting duty rosters.  
The app allows creating, editing, and displaying events, and exporting them in PDF and ICS.

## Features

- 📅 **Event Management**  
  - Add new events, edit or delete existing ones  
  - Recurrence (daily, weekly, monthly, yearly)  
  - Color tagging per event  
  - Dynamic custom fields (`xkal`), e.g., modules, teams, etc.  

- ⚙️ **Calendar Configuration**  
  - Freely configurable columns (title, location, description, custom fields …)  
  - Select fields with color mapping for options  
  - Logo upload per calendar  
  - Export settings (colors, headers and footers, orientation …)  

- 📤 **Exports**  
  - PDF export with colored tables, date column, optional logo, and footer text  
  - ICS files for subscribing in external calendar apps  
  - QR codes for quick subscription on mobile devices  

## Tech

- **Frontend:** React (Hooks, Functional Components), Fetch API  
- **Backend:** PHP 8  
  - Loads and saves configurations (`configs/*.json`)  
  - Imports/Exports ICS files (`calendars/*.ics`)  
  - PDF export with an FPDF/TCPDF-like renderer  
  - Logo uploads via `upload_logo.php`  

## Files & Structure

- `src/CalendarSettings.jsx` – Manage calendar configuration  
- `src/NewEvent.jsx` – Dialog for creating and editing events  
- `src/CalendarInfoBox.jsx` – Info box with QR code for ICS feed  
- `export_calendar.php` – Generates the PDF export  
- `get_calendar_config.php` – Provides the JSON configuration of a calendar  
- `upload_logo.php` – File upload for logos  

## Setup

1. Clone the repository or place the files into your web root.  
2. Create the following directories if they are missing and make them writable:  
   - `configs/` (JSON configs)  
   - `calendars/` (ICS files)  
   - `logos/` (uploaded logos)  
3. Check PHP settings: `file_uploads = On`, `upload_max_filesize`, `post_max_size`.  
4. Open in the browser: `https://<your-domain>/`.

## Notes

- Umlauts in PDF are supported by the chosen font (ensure UTF-8).  
- Colors for select options are stored in the configuration under `exportSettings.Colors`.  
- Logo files automatically receive a unique UID as filename.  
