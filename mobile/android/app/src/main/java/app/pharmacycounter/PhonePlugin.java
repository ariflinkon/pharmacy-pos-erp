package app.pharmacycounter;

import android.content.ActivityNotFoundException;
import android.content.Context;
import android.content.Intent;
import android.net.Uri;
import android.os.Environment;
import android.print.PrintAttributes;
import android.print.PrintManager;
import android.util.Base64;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import androidx.core.content.FileProvider;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;
import java.io.File;
import java.io.FileOutputStream;
import java.io.IOException;

/** Printing and opening files, which a page inside an app cannot do by itself. */
@CapacitorPlugin(name = "Phone")
public class PhonePlugin extends Plugin {

    /** The fonts of a memo lie beside the interface. */
    private static final String HOME = "file:///android_asset/public/";

    /** Kept until the print dialogue has taken the page over. */
    private WebView paper;

    @PluginMethod
    public void print(PluginCall call) {
        String html = call.getString("html");
        String name = call.getString("name", "memo");
        if (html == null) {
            call.reject("NO_PAGE");
            return;
        }
        getActivity()
            .runOnUiThread(() -> {
                paper = new WebView(getActivity());
                paper.getSettings().setJavaScriptEnabled(false);
                paper.getSettings().setAllowFileAccess(true);
                paper.setWebViewClient(
                    new WebViewClient() {
                        private boolean sent = false;

                        @Override
                        public void onPageFinished(WebView view, String url) {
                            if (sent) {
                                return;
                            }
                            sent = true;
                            PrintManager printer = (PrintManager) getActivity().getSystemService(Context.PRINT_SERVICE);
                            if (printer == null) {
                                call.reject("NO_PRINTER");
                            } else {
                                printer.print(name, view.createPrintDocumentAdapter(name), new PrintAttributes.Builder().build());
                                call.resolve();
                            }
                            paper = null;
                        }
                    }
                );
                paper.loadDataWithBaseURL(HOME, html, "text/html", "UTF-8", null);
            });
    }

    @PluginMethod
    public void open(PluginCall call) {
        String data = call.getString("data");
        String type = call.getString("type", "application/octet-stream");
        String name = new File(call.getString("name", "file")).getName();
        if (data == null || name.isEmpty()) {
            call.reject("NO_FILE");
            return;
        }
        File folder = new File(getContext().getCacheDir(), "opened");
        clear(folder);
        File file = new File(folder, name);
        try {
            if (!folder.isDirectory() && !folder.mkdirs()) {
                throw new IOException("folder");
            }
            try (FileOutputStream out = new FileOutputStream(file)) {
                out.write(Base64.decode(data, Base64.DEFAULT));
            }
        } catch (IOException | IllegalArgumentException e) {
            call.reject("NOT_KEPT");
            return;
        }
        Uri address = FileProvider.getUriForFile(getContext(), getContext().getPackageName() + ".fileprovider", file);
        Intent view = new Intent(Intent.ACTION_VIEW).setDataAndType(address, type).addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
        try {
            getActivity().startActivity(view);
        } catch (ActivityNotFoundException e) {
            Intent send = new Intent(Intent.ACTION_SEND).setType(type).putExtra(Intent.EXTRA_STREAM, address).addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
            getActivity().startActivity(Intent.createChooser(send, name));
        }
        call.resolve();
    }

    /** A register or a memo does not stay behind in the phone: the one before goes when the next is opened, and all go when the app starts. */
    @Override
    public void load() {
        clear(new File(getContext().getCacheDir(), "opened"));
        // Pictures of prescriptions that were taken and sent the last time.
        clear(getContext().getExternalFilesDir(Environment.DIRECTORY_PICTURES));
    }

    private static void clear(File folder) {
        File[] old = folder == null ? null : folder.listFiles();
        if (old != null) {
            for (File f : old) {
                f.delete();
            }
        }
    }
}
