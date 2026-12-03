#import <AppKit/AppKit.h>
#import <WebKit/WebKit.h>
#import <UserNotifications/UserNotifications.h>

static NSString *const Home = @"http://127.0.0.1:3000/";
static BOOL isWorkbenchURL(NSURL *url) {
    return [url.scheme isEqualToString:@"http"] && [url.host isEqualToString:@"127.0.0.1"]
        && url.port.integerValue == 3000 && !url.user && !url.password;
}

@interface Workbench : NSObject <NSApplicationDelegate, WKNavigationDelegate, WKUIDelegate, WKDownloadDelegate, WKScriptMessageHandlerWithReply, UNUserNotificationCenterDelegate>
@property (strong) NSWindow *window;
@property (strong) WKWebView *web;
@property (strong) NSTextField *status;
@property (strong) NSURL *landing;
@property (strong) NSMapTable<WKDownload *, NSURL *> *saveURLs;
@property (strong) NSMapTable<WKDownload *, NSURL *> *temporaryURLs;
@end

@implementation Workbench
- (void)applicationWillFinishLaunching:(NSNotification *)note {
    [UNUserNotificationCenter currentNotificationCenter].delegate = self;
}

- (void)userContentController:(WKUserContentController *)controller didReceiveScriptMessage:(WKScriptMessage *)message replyHandler:(void (^)(id, NSString *))reply {
    if (!message.frameInfo.isMainFrame || !isWorkbenchURL(message.frameInfo.request.URL) || ![message.body isEqual:@"authorize"]) {
        reply(nil, @"无效的通知授权请求");
        return;
    }
    [[UNUserNotificationCenter currentNotificationCenter] requestAuthorizationWithOptions:UNAuthorizationOptionAlert
        completionHandler:^(BOOL granted, NSError *error) {
            dispatch_async(dispatch_get_main_queue(), ^{ reply(granted ? @"allowed" : @"denied", error.localizedDescription); });
        }];
}

- (void)userNotificationCenter:(UNUserNotificationCenter *)center willPresentNotification:(UNNotification *)notification withCompletionHandler:(void (^)(UNNotificationPresentationOptions))completion {
    completion(UNNotificationPresentationOptionBanner | UNNotificationPresentationOptionList);
}

- (void)userNotificationCenter:(UNUserNotificationCenter *)center didReceiveNotificationResponse:(UNNotificationResponse *)response withCompletionHandler:(void (^)(void))completion {
    NSString *target = response.notification.request.content.userInfo[@"target"];
    if (![target isKindOfClass:NSString.class] || ![target hasPrefix:@"tasks/"] && ![target hasPrefix:@"attention"]) target = @"attention";
    NSURL *url = [NSURL URLWithString:[Home stringByAppendingFormat:@"#%@",target]];
    dispatch_async(dispatch_get_main_queue(), ^{
        self.landing = isWorkbenchURL(url) ? url : [NSURL URLWithString:[Home stringByAppendingString:@"#attention"]];
        if (self.web) {
            [self.web loadRequest:[NSURLRequest requestWithURL:self.landing]];
            [self.window makeKeyAndOrderFront:nil];
            [NSApp activateIgnoringOtherApps:YES];
        }
        completion();
    });
}

- (void)applicationDidFinishLaunching:(NSNotification *)note {
    self.saveURLs = [NSMapTable strongToStrongObjectsMapTable];
    self.temporaryURLs = [NSMapTable strongToStrongObjectsMapTable];
    NSURL *saved = [[NSUserDefaults standardUserDefaults] URLForKey:@"lastPage"];
    if (!self.landing) self.landing = isWorkbenchURL(saved) && [saved.path isEqualToString:@"/"] ? saved : [NSURL URLWithString:Home];
    self.window = [[NSWindow alloc] initWithContentRect:NSMakeRect(0, 0, 1180, 820)
        styleMask:NSWindowStyleMaskTitled | NSWindowStyleMaskClosable | NSWindowStyleMaskMiniaturizable | NSWindowStyleMaskResizable
        backing:NSBackingStoreBuffered defer:NO];
    self.window.title = @"我的工作台 · 正在连接";
    self.window.releasedWhenClosed = NO;
    self.window.minSize = NSMakeSize(400, 360);
    [self.window center];
    [self.window setFrameAutosaveName:@"WorkbenchWindow"];
    NSView *content = self.window.contentView;
    WKWebViewConfiguration *configuration = [WKWebViewConfiguration new];
    [configuration.userContentController addScriptMessageHandlerWithReply:self contentWorld:WKContentWorld.pageWorld name:@"benchNotifications"];
    configuration.applicationNameForUserAgent = @"MyBenchDesktop/1.0";
    self.web = [[WKWebView alloc] initWithFrame:content.bounds configuration:configuration];
    self.web.autoresizingMask = NSViewWidthSizable | NSViewHeightSizable;
    self.web.allowsBackForwardNavigationGestures = YES;
    self.web.navigationDelegate = self;
    self.web.UIDelegate = self;
    [content addSubview:self.web];
    self.status = [NSTextField labelWithString:@"正在连接本地工作台…"];
    self.status.translatesAutoresizingMaskIntoConstraints = NO;
    [content addSubview:self.status];
    [NSLayoutConstraint activateConstraints:@[
        [self.status.centerXAnchor constraintEqualToAnchor:content.centerXAnchor],
        [self.status.centerYAnchor constraintEqualToAnchor:content.centerYAnchor],
    ]];
    [self.window makeKeyAndOrderFront:nil];
    [NSApp activateIgnoringOtherApps:YES];
    [self connect];
}

- (void)connect {
    [NSObject cancelPreviousPerformRequestsWithTarget:self selector:@selector(connect) object:nil];
    NSURLRequest *probe = [NSURLRequest requestWithURL:[NSURL URLWithString:[Home stringByAppendingString:@"desktop/ready"]]
        cachePolicy:NSURLRequestReloadIgnoringLocalCacheData timeoutInterval:3];
    [[[NSURLSession sharedSession] dataTaskWithRequest:probe completionHandler:^(NSData *data, NSURLResponse *response, NSError *error) {
        dispatch_async(dispatch_get_main_queue(), ^{
            NSHTTPURLResponse *http = (NSHTTPURLResponse *)response;
            if (http.statusCode == 204 && [[http valueForHTTPHeaderField:@"X-My-Bench"] isEqualToString:@"desktop"]) {
                [self.web loadRequest:[NSURLRequest requestWithURL:self.landing]];
            } else {
                [self retryConnection];
            }
        });
    }] resume];
}

- (void)retryConnection {
    self.status.stringValue = @"正在等待本地服务，将自动重试…";
    self.status.hidden = NO;
    self.web.hidden = YES;
    [NSObject cancelPreviousPerformRequestsWithTarget:self selector:@selector(connect) object:nil];
    [self performSelector:@selector(connect) withObject:nil afterDelay:3.0];
}

- (void)webView:(WKWebView *)web didFinishNavigation:(WKNavigation *)navigation {
    self.window.title = @"我的工作台";
    self.web.hidden = NO;
    self.status.hidden = YES;
    [self.window makeFirstResponder:web];
}

- (void)webView:(WKWebView *)web didFailProvisionalNavigation:(WKNavigation *)navigation withError:(NSError *)error {
    if (error.code != NSURLErrorCancelled && [error.domain isEqualToString:NSURLErrorDomain]) [self retryConnection];
}

- (void)webViewWebContentProcessDidTerminate:(WKWebView *)web {
    if (isWorkbenchURL(web.URL) && [web.URL.path isEqualToString:@"/"]) self.landing = web.URL;
    [self retryConnection];
}

- (void)webView:(WKWebView *)web decidePolicyForNavigationAction:(WKNavigationAction *)action decisionHandler:(void (^)(WKNavigationActionPolicy))decide {
    NSURL *url = action.request.URL;
    if (isWorkbenchURL(url)) {
        if (!action.targetFrame) {
            decide(WKNavigationActionPolicyCancel);
            [web loadRequest:action.request];
        } else {
            decide(action.shouldPerformDownload ? WKNavigationActionPolicyDownload : WKNavigationActionPolicyAllow);
        }
        return;
    }
    decide(WKNavigationActionPolicyCancel);
    if (action.navigationType == WKNavigationTypeLinkActivated && ([@[@"http", @"https"] containsObject:url.scheme])) {
        [[NSWorkspace sharedWorkspace] openURL:url];
    }
}

- (void)webView:(WKWebView *)web decidePolicyForNavigationResponse:(WKNavigationResponse *)navigation decisionHandler:(void (^)(WKNavigationResponsePolicy))decide {
    NSHTTPURLResponse *response = (NSHTTPURLResponse *)navigation.response;
    if (!isWorkbenchURL(response.URL)) { decide(WKNavigationResponsePolicyCancel); return; }
    NSString *disposition = [[response valueForHTTPHeaderField:@"Content-Disposition"] lowercaseString];
    if ([disposition hasPrefix:@"attachment"] || !navigation.canShowMIMEType) {
        decide(WKNavigationResponsePolicyDownload);
    } else if (navigation.isForMainFrame && response.statusCode >= 500) {
        decide(WKNavigationResponsePolicyCancel);
        [self retryConnection];
    } else {
        decide(WKNavigationResponsePolicyAllow);
    }
}

- (void)webView:(WKWebView *)web runOpenPanelWithParameters:(WKOpenPanelParameters *)options initiatedByFrame:(WKFrameInfo *)frame completionHandler:(void (^)(NSArray<NSURL *> *))complete {
    NSOpenPanel *panel = [NSOpenPanel openPanel];
    panel.allowsMultipleSelection = options.allowsMultipleSelection;
    panel.canChooseDirectories = options.allowsDirectories;
    [panel beginSheetModalForWindow:self.window completionHandler:^(NSModalResponse answer) {
        complete(answer == NSModalResponseOK ? panel.URLs : nil);
    }];
}

- (void)webView:(WKWebView *)web navigationAction:(WKNavigationAction *)action didBecomeDownload:(WKDownload *)download { download.delegate = self; }
- (void)webView:(WKWebView *)web navigationResponse:(WKNavigationResponse *)response didBecomeDownload:(WKDownload *)download { download.delegate = self; }

- (void)download:(WKDownload *)download decideDestinationUsingResponse:(NSURLResponse *)response suggestedFilename:(NSString *)name completionHandler:(void (^)(NSURL *))complete {
    NSSavePanel *panel = [NSSavePanel savePanel];
    panel.nameFieldStringValue = name.lastPathComponent;
    [panel beginSheetModalForWindow:self.window completionHandler:^(NSModalResponse answer) {
        if (answer != NSModalResponseOK) { complete(nil); return; }
        NSError *error = nil;
        NSURL *dir = [[NSFileManager defaultManager] URLForDirectory:NSItemReplacementDirectory inDomain:NSUserDomainMask appropriateForURL:panel.URL create:YES error:&error];
        if (!dir) { complete(nil); [NSApp presentError:error]; return; }
        NSURL *temp = [dir URLByAppendingPathComponent:@"download"];
        [self.saveURLs setObject:panel.URL forKey:download];
        [self.temporaryURLs setObject:temp forKey:download];
        complete(temp);
    }];
}

- (void)clearDownload:(WKDownload *)download {
    NSURL *temp = [self.temporaryURLs objectForKey:download];
    if (temp) [[NSFileManager defaultManager] removeItemAtURL:temp.URLByDeletingLastPathComponent error:NULL];
    [self.saveURLs removeObjectForKey:download];
    [self.temporaryURLs removeObjectForKey:download];
}

- (void)downloadDidFinish:(WKDownload *)download {
    NSURL *dest = [self.saveURLs objectForKey:download];
    NSURL *temp = [self.temporaryURLs objectForKey:download];
    NSFileManager *files = [NSFileManager defaultManager];
    NSError *error = nil;
    if ([files fileExistsAtPath:dest.path]) {
        [files replaceItemAtURL:dest withItemAtURL:temp backupItemName:nil options:0 resultingItemURL:NULL error:&error];
    } else {
        [files moveItemAtURL:temp toURL:dest error:&error];
    }
    if (error) [NSApp presentError:error];
    [self clearDownload:download];
}
- (void)download:(WKDownload *)download didFailWithError:(NSError *)error resumeData:(NSData *)data {
    [self clearDownload:download];
    if (error.code != NSURLErrorCancelled) [NSApp presentError:error];
}

- (void)reload:(id)sender { if (self.status.hidden) [self.web reload]; else [self connect]; }
- (BOOL)applicationShouldTerminateAfterLastWindowClosed:(NSApplication *)app { return YES; }
- (void)applicationWillTerminate:(NSNotification *)note {
    NSURL *url = self.web.URL;
    if (isWorkbenchURL(url) && [url.path isEqualToString:@"/"]) [[NSUserDefaults standardUserDefaults] setURL:url forKey:@"lastPage"];
}
@end

static NSMenu *submenu(NSMenu *bar, NSString *title) {
    NSMenuItem *item = [bar addItemWithTitle:title action:nil keyEquivalent:@""];
    item.submenu = [[NSMenu alloc] initWithTitle:title];
    return item.submenu;
}

// The per-user reminder service invokes this bundle without opening a window.
static int notificationCommand(NSArray<NSString *> *args) {
    UNUserNotificationCenter *center = [UNUserNotificationCenter currentNotificationCenter];
    BOOL statusOnly = [args[1] isEqual:@"--notification-status"];
    if (!statusOnly && args.count != 5) return 64;
    __block int result = 75;
    __block BOOL finished = NO;
    void (^finish)(int) = ^(int code) {
        dispatch_async(dispatch_get_main_queue(), ^{ result = code; finished = YES; });
    };
    [center getNotificationSettingsWithCompletionHandler:^(UNNotificationSettings *settings) {
        BOOL allowed = settings.authorizationStatus == UNAuthorizationStatusAuthorized;
        if (statusOnly) {
            printf("%s\n", allowed ? "authorized" : settings.authorizationStatus == UNAuthorizationStatusDenied ? "denied" : "not-authorized");
            finish(0); return;
        }
        if (!allowed) { finish(77); return; }
        [center getDeliveredNotificationsWithCompletionHandler:^(NSArray<UNNotification *> *delivered) {
            for (UNNotification *entry in delivered) {
                if ([entry.request.identifier isEqual:args[2]]) { finish(0); return; }
            }
            UNMutableNotificationContent *content = [UNMutableNotificationContent new];
            content.title = @"我的工作台";
            content.body = args[3];
            content.userInfo = @{@"target":args[4]};
            UNNotificationRequest *request = [UNNotificationRequest requestWithIdentifier:args[2] content:content trigger:nil];
            [center addNotificationRequest:request withCompletionHandler:^(NSError *error) { finish(error ? 75 : 0); }];
        }];
    }];
    NSDate *until = [NSDate dateWithTimeIntervalSinceNow:10];
    while (!finished && until.timeIntervalSinceNow > 0) {
        [[NSRunLoop currentRunLoop] runUntilDate:[NSDate dateWithTimeIntervalSinceNow:0.05]];
    }
    return result;
}

int main(int argc, const char *argv[]) {
    @autoreleasepool {
        NSArray<NSString *> *args = NSProcessInfo.processInfo.arguments;
        if (argc > 1 && ([args[1] isEqual:@"--notify"] || [args[1] isEqual:@"--notification-status"])) return notificationCommand(args);
        NSApplication *app = [NSApplication sharedApplication];
        __attribute__((objc_precise_lifetime)) Workbench *delegate = [Workbench new];
        app.delegate = delegate;
        [app setActivationPolicy:NSApplicationActivationPolicyRegular];
        NSMenu *bar = [NSMenu new];
        NSMenu *main = submenu(bar, @"我的工作台");
        [main addItemWithTitle:@"退出我的工作台" action:@selector(terminate:) keyEquivalent:@"q"];
        NSMenu *edit = submenu(bar, @"编辑");
        [edit addItemWithTitle:@"撤销" action:@selector(undo:) keyEquivalent:@"z"];
        [edit addItemWithTitle:@"重做" action:@selector(redo:) keyEquivalent:@"Z"];
        [edit addItem:[NSMenuItem separatorItem]];
        [edit addItemWithTitle:@"剪切" action:@selector(cut:) keyEquivalent:@"x"];
        [edit addItemWithTitle:@"复制" action:@selector(copy:) keyEquivalent:@"c"];
        [edit addItemWithTitle:@"粘贴" action:@selector(paste:) keyEquivalent:@"v"];
        [edit addItemWithTitle:@"全选" action:@selector(selectAll:) keyEquivalent:@"a"];
        NSMenu *window = submenu(bar, @"窗口");
        [window addItemWithTitle:@"刷新" action:@selector(reload:) keyEquivalent:@"r"].target = delegate;
        [window addItemWithTitle:@"最小化" action:@selector(performMiniaturize:) keyEquivalent:@"m"];
        [window addItemWithTitle:@"关闭窗口" action:@selector(performClose:) keyEquivalent:@"w"];
        app.mainMenu = bar;
        [app run];
    }
    return 0;
}
